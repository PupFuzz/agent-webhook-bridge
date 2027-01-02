#!/usr/bin/env node
// Reference channel MCP server for the agent-webhook-bridge's channel_push handler.
//
// Unix domain socket is the recommended default for the same-host case; HTTP is
// available behind BRIDGE_CHANNEL_TRANSPORT=http for SSH-tunneled multi-host setups.
//
// Topology:
//
//   agent-webhook-bridge (Laravel)
//        │  ChannelPushHandler (app/Bridge/Handlers/ChannelPushHandler.php) runs
//        │  synchronously in the webhook request and POSTs over UDS (default)
//        │  or http://127.0.0.1:8788
//        ▼
//   THIS SERVER (Node MCP child of Claude Code, spawned over stdio)
//        │  forwards as notifications/claude/channel
//        ▼
//   Claude Code surfaces in conversation as
//        <channel source="agent-webhook-bridge" kind="..." target_id="...">
//          {"intent": {...}}
//        </channel>
//
// Per the Claude Code channels reference
// (https://code.claude.com/docs/en/channels-reference), a channel server:
//   1. declares `capabilities.experimental['claude/channel'] = {}`
//   2. emits `notifications/claude/channel` events with
//      `{ content: string, meta?: Record<string, string> }`
//   3. connects over stdio (Claude Code spawns the process)
//
// This server is INTENTIONALLY MINIMAL. Treat it as a worked example to copy
// into your own deployment, not a production daemon. The bridge ships the
// handler; the server lifecycle is the operator's concern.

import { Server } from '@modelcontextprotocol/sdk/server/index.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import {
  ListToolsRequestSchema,
  CallToolRequestSchema,
} from '@modelcontextprotocol/sdk/types.js';
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
// Helpers split into sibling modules so they can be tested directly (this file
// self-executes on import) and shared with the client updater: channel-lib.mjs
// holds the relay contract and the bridge transport, entry.mjs the channel's socket and
// `.FAILED` marker paths (its own refusals write the same marker). Plain ESM, no build
// step; consumers copy the whole directory, and the client pack carries it whole.
import {
  deriveMeta,
  relayBridgeResponse,
  boardToolsTransport,
  redactUrl,
  sshRoundTrip,
  httpRoundTrip,
  launchIdentity,
  clientUpdateInstruction,
  errorDetail,
  readClientVersion,
  readServedToolsCache,
  resolveServedTools,
  burstWindowMs,
  BurstWindow,
} from './channel-lib.mjs';
import { channelSocketPath, failureMarkerPath } from './entry.mjs';

const SERVER_NAME = process.env.BRIDGE_CHANNEL_NAME || 'agent-webhook-bridge';
const TRANSPORT = (process.env.BRIDGE_CHANNEL_TRANSPORT || 'unix').toLowerCase();
const SHARED_TOKEN = process.env.BRIDGE_CHANNEL_TOKEN || '';
// Any local user, and any web page open on this machine, can reach the loopback port, so without a
// token the http listener is not opened. Only the channel is off: the tools run over stdio, and the
// process stays up for them.
const CHANNEL_REFUSED =
  TRANSPORT === 'http' && !SHARED_TOKEN
    ? 'BRIDGE_CHANNEL_TRANSPORT=http needs BRIDGE_CHANNEL_TOKEN, which is not set, so the channel is not opened — ' +
      'THIS Claude Code session is deaf to live-wake. Set it to the token the bridge sends ' +
      "(the file that channel.auth.token_path names in this agent's YAML) and restart the session"
    : null;
// The per-thread burst window (DL-516); channel-lib.mjs owns the rules.
const BURST_WINDOW = burstWindowMs(process.env);

// Two-way board tools (DL-217), advertised on a TRI-STATE. When on, this server
// ALSO advertises the `tools` MCP capability and PROXIES tools/call to the bridge's
// loopback POST /agent-tools/call with the per-agent bearer. It stays a DUMB PIPE:
// no board logic, no kanban token, no retry. The advertise decision:
//   BRIDGE_CHANNEL_TOOLS === '1'  → force ON.
//   BRIDGE_CHANNEL_TOOLS === '0' or ''  → OFF (explicit opt-out; an empty string
//                                          does NOT enable).
//   BRIDGE_CHANNEL_TOOLS unset  → advertise IFF BRIDGE_TOOLS_ENDPOINT is set AND a
//                                 bearer resolves (wire the one endpoint line and
//                                 the tools come on for free; a bare channel agent
//                                 with no tools wiring advertises nothing).
// The transport is EXCLUSIVE (single-valued per seat, v1): either the HTTP loopback
// endpoint OR the SSH-forced-command target — never both (a startup refuse enforces it).
//
// HTTP transport (BRIDGE_TOOLS_ENDPOINT + a bearer):
//   BRIDGE_TOOLS_ENDPOINT    — the bridge's loopback URL for the call ingress,
//                              e.g. http://127.0.0.1:8787/agent-tools/call
//   BRIDGE_TOOLS_TOKEN       — the bearer value, OR
//   BRIDGE_TOOLS_TOKEN_FILE  — a path (chmod 600) to read it from, OR
//   (fallback) BRIDGE_CHANNEL_TOKEN — reused when neither explicit tools token is
//                              configured (the default-ON model: the impl↔PM shared
//                              channel token IS the bearer, no new credential).
//
// SSH-forced-command transport (card 4952 — no bearer, no forwarding, works on an
// AllowTcpForwarding-remote seat where the HTTP loopback tunnel cannot):
//   BRIDGE_TOOLS_SSH_TARGET  — user@host of the bridge box; the client passes NO
//                              command (sshd substitutes the pinned bridge:tools-call).
//   BRIDGE_TOOLS_SSH_KEY     — optional path to the identity key (-i).
//   BRIDGE_TOOLS_SSH_PORT    — optional ssh port (-p).
const CHANNEL_TOOLS_ENV = process.env.BRIDGE_CHANNEL_TOOLS;
const TOOLS_ENDPOINT = process.env.BRIDGE_TOOLS_ENDPOINT || '';
const TOOLS_SSH_TARGET = process.env.BRIDGE_TOOLS_SSH_TARGET || '';
const TOOLS_SSH_KEY = process.env.BRIDGE_TOOLS_SSH_KEY || '';
const TOOLS_SSH_PORT = process.env.BRIDGE_TOOLS_SSH_PORT || '';
// Overall client-side deadline for one ssh board-tools round-trip. `-o ConnectTimeout`
// (below) bounds only the TCP/handshake; this caps the WHOLE call so a host that
// connects then hangs — or a wedged forced command — cannot pin the tools/call
// indefinitely or leak the child. Mirrors the PHP probe posture
// (SystemSshProbeEnvironment::sshRoundTrip: ConnectTimeout=10 + a 30s process timeout).
const TOOLS_SSH_DEADLINE_MS = 60000;
// How much of a failing ssh leg's stderr is held for the tool result (card#7709).
// Above `scrubSnippet`'s own 500-char bound so a credential line that starts inside
// the capture is still whole when the scrub anchors on it; the relay is what decides
// how much of it a caller finally sees.
const SSH_STDERR_CAPTURE_LIMIT = 2000;

// This server's OWN package version, sent on every board-tools call as `client_version`
// (card#8974 / DL-364) — `readClientVersion` in channel-lib.mjs owns why it is read from the
// manifest and why it is fail-soft.
const CLIENT_VERSION = readClientVersion();

// The version announced in the MCP `initialize` handshake (serverInfo) is that same
// once-read value — never a literal of its own, which is free to drift from the manifest
// the bump guard maintains. Unlike `client_version`, serverInfo.version cannot be omitted, so an
// unreadable manifest announces this sentinel: plainly not a release, never a plausible
// stale number.
const HANDSHAKE_VERSION = CLIENT_VERSION ?? '0.0.0-unreadable-manifest';

// The launch this server belongs to, when entry.mjs started it (card#10568): sent on every
// board-tools call as `launch`, so the bridge knows which release this launch runs.
// Null — and the key omitted — for a server started any other way.
const LAUNCH = launchIdentity(process.env);

function shouldAdvertiseTools() {
  if (CHANNEL_TOOLS_ENV === '1') {
    return true;
  }
  if (CHANNEL_TOOLS_ENV === '0' || CHANNEL_TOOLS_ENV === '') {
    return false;
  }
  // Unset: observable-intent default. The ssh branch is BEARER-FREE (DR2-5) — an ssh
  // target alone enables it, with NO token term (an `&& token` here would leave an
  // ssh-only seat dark). The HTTP branch still needs the endpoint line AND a bearer.
  // `invalid` is advertised too, as the endpoint+bearer rule always did: a call then refuses,
  // naming the fault, rather than the seat going dark with no tools and no reason.
  const kind = boardToolsTransport(process.env).kind;
  return kind === 'ssh' || kind === 'http' || kind === 'invalid';
}

// What the environment says. Which of the bridge tools are then advertised is the bridge's own
// answer for this agent (card#11283), resolved below once TOOL_DEFINITIONS exists.
const ENV_TOOLS_ON = shouldAdvertiseTools();

// clear_context is a LOCAL-EXEC self-management tool (card 5089), advertised on a gate
// that is ORTHOGONAL to the board tools above: it NEVER proxies to the bridge, so it has
// no endpoint/bearer/transport term. It can be advertised when the board tools are not,
// and vice versa. The helper it spawns clears THIS agent's own GNU screen window.
const CLEAR_AGENT_HELPER = 'clear-agent.sh';

// Idiomatic PATH resolution: search $PATH left-to-right for an executable `name`, exactly
// as a shell would, and return the first hit's resolved path (or null). No hardcoded dir.
function resolveOnPath(name) {
  const raw = process.env.PATH || '';
  if (!raw) {
    return null;
  }
  for (const dir of raw.split(path.delimiter)) {
    if (!dir) {
      continue;
    }
    const candidate = path.join(dir, name);
    try {
      fs.accessSync(candidate, fs.constants.X_OK);
      return candidate;
    } catch {
      // not in this dir, or present but not executable — keep searching
    }
  }
  return null;
}

// Advertise clear_context IFF this seat is inside a GNU screen session ($STY set) AND the
// clear-agent.sh helper is resolvable on PATH. Mirrors shouldAdvertiseTools()'s env-reading
// style but shares NONE of its terms — a bare-channel seat with tools off can still arm
// clear_context, and a fully board-tools-wired seat with no $STY/helper does not.
// ⚠ $STY IS GNU SCREEN ONLY — tmux sets $TMUX and is NOT covered by this gate; the
// refusal text says so, and README's own wording already did.
function shouldAdvertiseClearContext() {
  return Boolean(process.env.STY) && resolveOnPath(CLEAR_AGENT_HELPER) !== null;
}

const CLEAR_CONTEXT_ENABLED = shouldAdvertiseClearContext();

// The tool surface, hard-coded to mirror the bridge contract (DL-217; the
// correction tool is DL-326). Kept
// here because tools/list must advertise a schema; the bridge remains the single
// authority on validation/scoping — this is the MCP surface, not board logic. If
// the bridge contract changes, update both (a reference example server, by design).
const TOOL_DEFINITIONS = [
  {
    name: 'board_my_cards',
    description:
      'Return YOUR OWN cards on the board: every card ASSIGNED to you, in any lane or in ' +
      'none, plus the UNASSIGNED cards in your own swimlane (a card in your lane that ' +
      'another user holds is theirs, not yours). They are grouped by stage and ordered ' +
      'ACROSS lanes the way you should work them: the In Progress column, then the columns ' +
      'work is pulled from, then the rest, then finished ones (stage_rank names them); within ' +
      'a column by the board\'s own position (the PM\'s ranking), then card id. Each card carries swimlane_id, ' +
      'position and stage_id, its column\'s id: two columns can share a name, their cards are ' +
      'then listed under one cards_by_stage key, and stage_id tells them apart. The selection block says whether your assigned cards could be read ' +
      '(assignee_arm). Also returns any shared/coordination cards your bridge identity is ' +
      'scoped to. Read-only; ' +
      'the kanban token never leaves the bridge. Titles only by default — pass ' +
      'include_description when you need the SCOPE written on a card. EACH card list is ' +
      'CAPPED by default; every list carries a window block (total / returned / limit / ' +
      'truncated) and truncated: true means there is more behind it. NEVER read a truncated ' +
      'list as the whole board. The triage block orders your cards for review: ' +
      'cards with kanban priority 1 (High) outside a ' +
      'finished column come first (triage.top_tier), then In Progress, the pull columns, ' +
      'the rest, the finished columns. The card to work NEXT is board_next_card\'s, which ' +
      'does not read priority, so it can differ from triage.order[0]. Your own list is cut by COLUMN: every top-tier card ' +
      'is kept (so the list can exceed limit), each finished column shows at most its most ' +
      'recent card, and the other columns share the rest of limit from the top of each; ' +
      'cards_window.per_stage says how many each column holds and returned. Read more of ' +
      'one column with stage. The shared, tag and coordination lists keep the NEWEST cards ' +
      '(highest ids). A pull request shows up only through its card (pr_url). ' +
      'Each card carries assigned_user_id: the raw kanban user id holding it, or null ' +
      'when nobody does. That is how you tell a card another seat is already working ' +
      'from a free one WHEN THE COLUMN NEVER MOVED — the bridge resolves no name for ' +
      'it, so an id you do not recognise is somebody else. board_take_card is how you ' +
      'claim a free one — but ONLY in your own lanes or one already assigned to you: coordination cards appear in the ' +
      'coord_cards block of this same response, they are on a different board, and they ' +
      'are NOT takeable (the attempt is refused write-free and says so). ' +
      'A card outside your lane (another lane, or no lane) is listed only when it is ' +
      'ASSIGNED to you, so "none of my cards carry tag X" is not something this read can ' +
      'tell you about unassigned cards: pass tag to read every card on your board carrying ' +
      'that tag, whatever lane it is in and whoever holds it. ' +
      'A board fault ' +
      'that cannot clear (the bridge token revoked/rotated, or its scope too narrow ' +
      'to read) is REFUSED (422) naming the INSTALL fault — it is never an empty ' +
      'window and never a retryable upstream error, so do not retry it: tell your ' +
      'operator.',
    inputSchema: {
      type: 'object',
      properties: {
        include_description: {
          type: 'boolean',
          description:
            "Include each card's body (default false). Opt-in because a body is ~2 KB " +
            'and it is added to EVERY card the call returns, so it multiplies the ' +
            'response size by the number of cards — ask for it when starting work on a ' +
            'card, not when ' +
            'polling. A body longer than the bridge-configured per-card cap is cut and ' +
            'the card carries description_truncated: true; never read a truncated body ' +
            'as the whole scope.',
        },
        stage: {
          // ⛔ `anyOf`, NOT `type: ['integer','string']` — MEASURED, not preferred. A
          // strict JSON Schema validator REFUSES the array-valued form at COMPILE time
          // ("strict mode: use allowUnionTypes to allow union type keyword"), and a client
          // that cannot compile this schema drops board_my_cards entirely for every seat
          // that re-copies this directory. The `anyOf` form compiles under the same strict
          // validator and discriminates correctly (integer ok, string ok, boolean
          // rejected). Measured against ajv in strict mode, which is in this very tree.
          anyOf: [{ type: 'integer' }, { type: 'string' }],
          description:
            'Return only cards in ONE column of your product board. The NUMERIC stage id ' +
            'is the primary form (it is what each card reports under "stage" alongside ' +
            'the id the bridge groups by). A STRING is treated as a stage NAME, matched ' +
            'case-insensitively, and is REFUSED if it names no stage or more than one — ' +
            'the bridge never guesses which column you meant. Narrows the tag_cards read ' +
            'too. Does not apply to the coordination cards: those are on a different ' +
            'board, whose stage ids are unrelated to yours.',
        },
        limit: {
          type: 'integer',
          minimum: 1,
          description:
            'How many cards EACH list is cut to (the bridge default is deliberately ' +
            'small — a whole board of titles overflows a context window). Raise it only ' +
            'when you genuinely need a whole lane: the response grows in proportion. ' +
            'Prefer narrowing with stage. Your own list keeps every High-priority card past ' +
            'it, and shows a finished column one card until limit reaches the list total. ' +
            'Read the window block to see whether a cut happened and how much is behind it.',
        },
        tag: {
          type: 'string',
          description:
            'ONE tag, matched exactly (for example lane:A). Adds a tag_cards block: every ' +
            'live card on YOUR board carrying it, in ANY lane or in none, each with its own ' +
            'swimlane_id (null means the card is in no lane). The block counts the cards in ' +
            'other lanes (other_swimlanes) and in no lane (no_swimlane); a count the bridge ' +
            'could not stand behind is null with a reason in its *_unmeasured key — never ' +
            'read a null as zero. Terminal columns are left out unless include_terminal is ' +
            'true. Refused when it contains " * % / \\, a control character or any non-ASCII ' +
            'character (a kanban before v0.46.0 cannot match those exactly). Omit it and the response is ' +
            'exactly the default.',
        },
        include_terminal: {
          type: 'boolean',
          description:
            'Keep cards in terminal columns in the tag_cards read (default false). Which ' +
            'columns those are is the BOARD\'s declaration - its is_terminal flagged stages, ' +
            'or its lane_type done columns when it flags none - and the response says which ' +
            'answered in tag_cards.terminal_basis. Refused without tag.',
        },
      },
      additionalProperties: false,
    },
  },
  {
    name: 'board_next_card',
    description:
      'Return the ONE card you should work next, and why — or no card, and why not. It ' +
      'picks from exactly the cards board_my_cards lists as yours, in this order: the In ' +
      'Progress column, then Prioritized, then Backlog (by each column\'s role, whatever ' +
      'order the board draws them in), and within a column by the board\'s position (the ' +
      'PM\'s ranking), then card id. The card\'s priority field is never read, so this is ' +
      'not board_my_cards\' triage.order. ' +
      'In Review and Blocked/Gated cards are never returned. The answer is card (id, name, ' +
      'stage, why — e.g. "in progress, yours" or "top of Prioritized, nobody holds it") and ' +
      'remaining: how many more cards each of those columns holds. With no card it is ' +
      'card: null, a reason (no_cards, nothing_to_pull, or columns_unmapped with ' +
      'unmapped_reason) and the in_review and held counts. Read-only: claim the card with ' +
      'board_take_card. You decide whether to work it; the order is a default, not an ' +
      'order. A board fault that cannot clear is REFUSED (422) naming the INSTALL fault — ' +
      'never an empty answer: do not retry it, tell your operator.',
    inputSchema: {
      type: 'object',
      properties: {
        // None: the bridge refuses any key.
      },
      additionalProperties: false,
    },
  },
  {
    name: 'board_create_card',
    description:
      'Create a card in YOUR OWN swimlane (the swimlane is forced from your bridge ' +
      'identity — you cannot target another lane). The card is born untriaged and ' +
      'surfaces to the triage pass, and it is ASSIGNED TO YOU (your own kanban user, ' +
      'resolved from your bridge identity): the result\'s assigned_user_id says so, or is ' +
      'null with assignee_unset_reason naming why it is not known to be yours ' +
      '(assign_unconfirmed means the assignment got no answer and may have landed) — the ' +
      'card is created either way. Pass an idempotency_key to make retries safe: a retry ' +
      'that finds the card already created returns it, and assigns it to you if nobody holds it. ' +
      'The returned board_id/swimlane_id are READ BACK from the card and can differ ' +
      'from the scope you are configured for, which is returned beside them as ' +
      'configured_board_id/configured_swimlane_id. placement_observed: false means ' +
      'the bridge could not read the placement — both ids are then null and the ' +
      'response claims none; the card still exists and card_id is still the answer. ' +
      'A board fault that cannot clear (the bridge token revoked/rotated, its scope ' +
      'too narrow, or a value kanban itself rejects) is REFUSED (422) with NO card ' +
      'created — not a retryable upstream error, so do not retry it. The title and ' +
      'description must pass the same plain-language card rules kbcard applies ' +
      '(title-check / description-check give the same verdict without a write); a ' +
      'refusal (reason card_text_title / card_text_description) is kbcard\'s own ' +
      'text, with a suggested rewrite, plus the bridge\'s own lines where kbcard\'s ' +
      'advice does not fit this door, and nothing is sent.',
    inputSchema: {
      type: 'object',
      properties: {
        title: {
          type: 'string',
          description:
            "Card title (required, non-empty, at most 255 characters — kanban's own " +
            'limit). An over-long title is REFUSED (422) before any request is sent. ' +
            'It must also pass the plain-language title rules: T1 (at most 80 ' +
            'characters), T2 (no file path), T3 (no code identifier), T4 (no card, PR, ' +
            'issue or DL number), T5 (no leading [...] prefix), T6 (no WORD: prefix and ' +
            'no process jargon). What they refuse goes in the description\'s technical ' +
            'notes. No board tool takes a component: drop a leading [...] prefix ' +
            'from the title yourself.',
        },
        description: {
          type: 'string',
          description:
            'Card body (required). It must pass the filing bar and D1: a plain-language ' +
            'summary first, then the line "Technical notes (for agents)", then below it ' +
            'the agent detail and one "IMPACT: RUNTIME | SECURITY | REQUESTED | BELOW-BAR" ' +
            'line (REQUESTED also needs a "REQUESTED BY:" line, BELOW-BAR a ' +
            '"BELOW-BAR REASON:" line). When IMPACT is REQUESTED and the first ' +
            'non-empty REQUESTED BY: line starts with the word operator or the ' +
            'operator, the card also gets the tag operator-directed, and the ' +
            "result's derived_tags says so and why.",
        },
        tags: {
          type: 'array',
          items: { type: 'string' },
          description:
            'Optional caller tags. Reserved prefixes (created-by:, idem:, id:, type:), ' +
            'the retired owner tag (owner:) and the bare tag "triaged" are refused — ' +
            'claim a card with board_take_card instead — and each tag is capped at 64 ' +
            "characters (kanban's own limit).",
        },
        idempotency_key: {
          type: 'string',
          description:
            'Optional but recommended: [A-Za-z0-9.-]{1,64}, and shorter for your agent: ' +
            'the key is stored in the tag idem:<agent>:<key> (or, on a board that ' +
            'registers it, the idempotency_key payload key) and kanban caps a tag at ' +
            '64 characters, so the key may be at most 64 minus the length of ' +
            '"idem:<agent>:" for your agent name; a longer key is REFUSED (422) before ' +
            'any request is sent, naming your cap. Re-using it returns the ' +
            'same LIVE card instead of creating a duplicate. If that card was ARCHIVED ' +
            'the call is REFUSED (422) naming the card to unarchive — an archived card ' +
            'is a retire, so no replacement is created; pass a NEW key for new work.',
        },
      },
      required: ['title', 'description'],
      additionalProperties: false,
    },
  },
  {
    name: 'board_correct_card',
    description:
      'Correct a card that is YOURS — its name, description or tags — instead of ' +
      'minting a second card to say the first one is wrong. A card on your own ' +
      'board is yours when it carries your own bridge-written mint stamp (the ' +
      'created_by payload key, or the created-by: tag) OR ' +
      'is assigned to your own kanban user (resolved from your bridge identity — ' +
      'no argument names a user); the result says which one authorized the write ' +
      '(authorized_by: minted | assigned). Anything else is REFUSED, never ' +
      'silently ignored. A PRESENT argument is a ' +
      'correction and an ABSENT one leaves that field alone, so tags: [] means ' +
      '"drop my tags" and an empty description clears the body. Column moves, ' +
      'correlation refs (dl/pr/issue), external ids, card type and block_reason ' +
      'are NOT correctable here — each is refused by name with the authority that ' +
      'owns it. A PINNED card also refuses a name correction: a non-empty ' +
      'block_reason or a no-automove tag is a human freezing the card, and the ' +
      "bridge's own automation is refused the same write on the same card. " +
      'Because the correction is ONE patch with no half-applied form, a call ' +
      'sending name BESIDE description or tags then writes NEITHER — send those ' +
      'on their own, or ask whoever pinned it to lift the hold. ' +
      'Your tag list replaces only YOUR OWN tags: because kanban replaces ' +
      'the tag list wholesale, the bridge re-sends every tag on the card that is ' +
      "somebody else's — the ones you may not supply (created-by:, idem:, id:, " +
      'type:, owner:, triaged) AND the holds anyone may set but nobody else may drop ' +
      "(no-automove, plus your install's own hold tags).",
    inputSchema: {
      type: 'object',
      properties: {
        card_id: {
          type: 'integer',
          description:
            'The id of the card to correct, as board_my_cards reports it. Must be ' +
            'an integer — a decorated string is refused, never coerced.',
        },
        name: {
          type: 'string',
          description:
            'Replacement title (non-empty, at most 255 characters — kanban\'s own ' +
            'limit), held to the same plain-language title rules as board_create_card. ' +
            'There is no clear form — omit it to leave the title alone.',
        },
        description: {
          type: 'string',
          description:
            'Replacement body, held to the same filing bar and D1 as board_create_card. ' +
            'Present-and-empty CLEARS it (a clear is not held to them); omit it to ' +
            'leave it alone. A body that earns the operator-directed tag at create ' +
            'adds it here too, even when you send no tags (derived_tags in the ' +
            'result says so); the tag is only ever added, never removed.',
        },
        tags: {
          type: 'array',
          items: { type: 'string' },
          description:
            'Your replacement tag list (an empty list drops YOUR tags). The same ' +
            'reserved prefixes (created-by:, idem:, id:, type:, owner:) and the bare tag ' +
            '"triaged" are refused as at create, and each tag is capped at 64 ' +
            'characters (kanban\'s own limit). Tags that are not yours to drop are ' +
            'preserved: the reserved ones (a legacy owner: tag included) and any hold ' +
            'marker (no-automove).',
        },
      },
      required: ['card_id'],
      additionalProperties: false,
    },
  },
  {
    name: 'board_take_card',
    description:
      'CLAIM a card for yourself — write your own kanban USER ID into the board\'s ' +
      'assigned_user_id so another seat can see the work is taken even when the column ' +
      'has not moved. (It is a numeric id, never a name: nothing here resolves a seat ' +
      'name, which is why no user-naming argument exists.) Use it the moment you start ' +
      'on a card, not when you finish. ' +
      'START FORM: pass start: true when you BEGIN work on the card. In ONE write it ' +
      'moves the card to your board\'s In Progress column AND assigns it to you, then ' +
      'reads both back; the result says moved, assigned (whether THIS call wrote each), ' +
      'replaced (whom it took the card from, or null) and stage_id. A card already In ' +
      'Progress is assigned without a move. A card in any other column — Backlog when it ' +
      'is not a start column, In Review, a finished column — or a PINNED card it would ' +
      'have to move is REFUSED ' +
      '(422) and nothing is written; the refusal carries a reason code, and a take ' +
      'without start still claims the card where it is. ' +
      'NO argument names a user: the bridge works out which kanban user you ' +
      'are from the identity your call authenticated as, so there is NO argument for ' +
      'a user id and there never will be — you can claim a card for yourself and for ' +
      'nobody else. Sending assigned_user_id, assignee, user_id or any other ' +
      'user-naming argument is REFUSED and nothing is written. ' +
      'Scoped to cards on YOUR board in a lane you work (your own swimlane, or the ' +
      'shared one if your bridge is configured for it), or already ASSIGNED to you in any ' +
      'lane or in none (the result\'s in_scope_by says which: lane or assigned). You do NOT ' +
      'have to have filed the card: taking work somebody else queued for you is the point. ' +
      '⚠ NOT every card board_my_cards shows you — the coord_cards block of that ' +
      'response is a DIFFERENT board, addressed to you by tag rather than held in a ' +
      'lane, and those cards are not takeable here. The refusal names that as the likely ' +
      'cause when your bridge has a coordination leg. ' +
      'A card ALREADY HELD BY SOMEBODY ELSE (another kanban user as assignee, or — ' +
      'with no assignee — another seat\'s legacy owner: tag) is TAKEN OVER: it is ' +
      'reassigned to you, a card comment names whom it replaced, and the result says ' +
      'so (replaced, warning, takeover_confirmed, takeover_comment). Read the warning: ' +
      'that holder may still be working it, so talk to them. The exception is replacing ' +
      'the ASSIGNEE of a card in a FINISHED column (Done, Won\'t Do, Shipped to dev, ' +
      'Shipped to main) — that assignee is the record of who did the work, so it is ' +
      'REFUSED (422) and nothing is written, and so is replacing the assignee of a card ' +
      'whose column the bridge cannot show is unfinished. A card held only by a legacy ' +
      'owner: tag is taken wherever it sits (the tag stays on it). There is no override ' +
      'here; replacing a finished card\'s assignee is a decision for your operator. ' +
      'Re-taking a card you already hold SUCCEEDS and answers already_held: true, so it ' +
      'is safe to call again if you are unsure; it writes nothing, except that start: true ' +
      'on a held card still in a start column moves it to In Progress. ' +
      'A board fault that cannot clear (the bridge token revoked/rotated, or the ' +
      'writeback role unable to update tasks) is REFUSED (422) naming the INSTALL ' +
      'fault — do not retry it; tell your operator, quoting the message as-is.',
    inputSchema: {
      type: 'object',
      properties: {
        card_id: {
          type: 'integer',
          description:
            'The id of the card to claim, as board_my_cards reports it. Must be an ' +
            'integer — a decorated string is refused, never coerced.',
        },
        start: {
          type: 'boolean',
          description:
            'true to START the card: move it to In Progress and assign it to you in one ' +
            'write (see the tool description for which columns it starts from). Omit it, ' +
            'or pass false, for a plain claim that never moves the card. Must be a ' +
            'boolean — a string, number or null is refused, never coerced.',
        },
      },
      required: ['card_id'],
      additionalProperties: false,
    },
  },
  {
    name: 'board_comment_card',
    description:
      'APPEND a comment to a card on YOUR board — the safe way to add a note to a card. ' +
      'It never reads or replaces the card: board_correct_card\'s description REPLACES the ' +
      'whole body, so appending with it needs the card\'s current text first, and a card ' +
      'outside your board_my_cards window has none to give you. A comment is a new row under ' +
      'the card and cannot overwrite anything. ' +
      'Any LIVE card on your own board may be commented on — you do not need to have filed it, ' +
      'hold it, or work its lane. A card on another board (coord_cards included), an ARCHIVED ' +
      'card, or an id that is not on your board is REFUSED and nothing is written. ' +
      'The bridge writes "FROM: <your seat>" as the comment\'s FIRST line, from the identity ' +
      'your call authenticated as — no argument names the author, and every seat shares one ' +
      'kanban user, so that line is the attribution. ' +
      'APPEND-ONLY: there is no edit or delete. It takes card_id and content and nothing else. ' +
      'NOT idempotent: only a refusal (422) tells you nothing was written. Any other failure ' +
      '— a 502, a 500, a non-JSON answer, a failed ssh leg or a timeout — may have landed ' +
      'the comment, so re-sending it can post a duplicate. ' +
      'A board fault that cannot clear (the bridge token revoked/rotated, or the writeback ' +
      'role unable to create comments) is REFUSED (422) naming the INSTALL fault — do not ' +
      'retry it; tell your operator, quoting the message as-is.',
    inputSchema: {
      type: 'object',
      properties: {
        card_id: {
          type: 'integer',
          description:
            'The id of the card to comment on, as board_my_cards reports it. Must be an ' +
            'integer — a decorated string is refused, never coerced.',
        },
        content: {
          type: 'string',
          description:
            'The comment text (markdown). Trimmed; blank is refused. At most 65535 characters ' +
            'INCLUDING the bridge\'s "FROM: <your seat>" line and the blank line after it ' +
            '(kanban\'s own limit).',
        },
      },
      required: ['card_id', 'content'],
      additionalProperties: false,
    },
  },
  {
    name: 'board_get_cards',
    description:
      'Read cards you already know the ids of in ONE call, whatever lane, column or archive ' +
      'state they are in. EVERY id you send comes back exactly once, in the order ' +
      'you sent it, with a status: found (live on your board), archived (on your board, ' +
      'archived), other_board (the id is a card on a different board, the coordination board ' +
      'included; nothing of that card is returned), or not_found (no card has that id, or it ' +
      'is in kanban\'s trash). An id is never silently left out. found and archived entries ' +
      'carry the card under card, each with its swimlane_id (null means no lane) and its ' +
      'position. Card order within a column IS its priority order: sort by (position, id) ' +
      'ascending within a stage — the lowest position is the top card. Read-only. ' +
      'There is no window here, so no truncated flag: nothing is cut, because the request ' +
      'itself is bounded. Where the bridge cannot establish a status for an id it REFUSES the ' +
      'whole call (422) and says why; it never answers with a hole. A board fault that cannot ' +
      'clear (the bridge token revoked/rotated, or its scope too narrow to read) is REFUSED ' +
      '(422) naming the INSTALL fault — do not retry it; tell your operator.',
    inputSchema: {
      type: 'object',
      properties: {
        ids: {
          type: 'array',
          items: { type: 'integer', minimum: 1 },
          minItems: 1,
          maxItems: 52,
          description:
            'The card ids to read (at most 52, each once). Integers only — a decorated string ' +
            'is refused, never coerced. A repeated id is refused.',
        },
        fields: {
          type: 'array',
          items: {
            type: 'string',
            enum: ['id', 'name', 'stage', 'stage_id', 'position', 'swimlane_id', 'tags', 'assigned_user_id', 'dl_number', 'pr_number', 'pr_url', 'source', 'updated_at', 'description'],
          },
          description:
            'Which card fields to return. Omit it for every field EXCEPT description. ' +
            'description is opt-in per call: name it here to get each card\'s body (with ' +
            'description_truncated: true when the bridge cut it — never read a cut body as ' +
            'the whole scope). An empty list returns statuses only.',
        },
      },
      required: ['ids'],
      additionalProperties: false,
    },
  },
  {
    name: 'board_get_card_comments',
    description:
      'Read the COMMENTS on one card on YOUR board, NEWEST FIRST, a page at a time — the way to ' +
      'read back results you (or another seat) recorded with board_comment_card. Any card on your ' +
      'own board qualifies, live or archived, in any lane (card_status says which). A card on ' +
      'another board (coord_cards included), a card in kanban\'s trash, or an id no card has is ' +
      'REFUSED (422, reason out_of_scope) and nothing of it is returned. ' +
      'Each comment carries id, author (the kanban user_id that posted it — every seat posts as ' +
      'the bridge\'s ONE writeback user, so it does not say which seat), created_at, body, and ' +
      'writer: the seat named by the bridge\'s own first line "FROM: <seat>" (exactly as ' +
      'board_comment_card writes it), and ONLY when the comment\'s kanban author is that ' +
      'writeback user — the same line typed by anyone else gives null. writer_check says ' +
      'whether that was checked: verified, no_attribution_line, or unavailable (the bridge ' +
      'could not tell who its writeback user is, so every writer is null). total counts every comment ' +
      'that matches since, across all pages; next_cursor is null on the last page. ' +
      'Read-only. A card with no comments is a successful empty page; a read that FAILED is ' +
      'never one — it is refused (422) with a reason (comments_unreadable, card_gone, ' +
      'board_read_failed) or answered 502 (retry). A board fault that cannot clear (the bridge ' +
      'token revoked/rotated, or its scope too narrow to read) is REFUSED (422) naming the ' +
      'INSTALL fault — do not retry it; tell your operator.',
    inputSchema: {
      type: 'object',
      properties: {
        card_id: {
          type: 'integer',
          description:
            'The id of the card whose comments to read, as board_my_cards reports it. Must be ' +
            'an integer — a decorated string is refused, never coerced.',
        },
        limit: {
          type: 'integer',
          minimum: 1,
          maximum: 50,
          description:
            'How many comments in one page, newest first (at most 50; default 10). A comment can ' +
            'be long, so a smaller page is the way to bound the answer.',
        },
        cursor: {
          type: 'string',
          description:
            'The next_cursor of the previous page, passed back unchanged, for the next page. Omit ' +
            'it for the first page. It belongs to the card it came from.',
        },
        since: {
          type: 'string',
          description:
            'Return only comments created AFTER this instant: an ISO-8601 timestamp with a time ' +
            'and an offset, e.g. 2026-10-19T14:00:00Z. A date alone or a time with no offset is ' +
            'refused.',
        },
      },
      required: ['card_id'],
      additionalProperties: false,
    },
  },
  {
    name: 'board_search',
    description:
      'Search the cards on YOUR board by filter and get the MATCHES ONLY — no lane list, no column ' +
      'list, no grouping. Every filter is applied by the board itself (except lane: unrouted\'s ' +
      'unassigned test, which the board has no term for: the bridge applies it to the rows the ' +
      'board returns), and the filters combine ' +
      '(AND). lane defaults to any: cards in every lane of your board, each with its swimlane_id ' +
      '(null means no lane). lane: unrouted is the routing queue — the UNASSIGNED cards in no ' +
      'lane, or in a lane that is no agent\'s home lane on this bridge; home_lanes names the lanes ' +
      'it left out, and a lane that is home to an agent on ANOTHER bridge shows up as unrouted. ' +
      'Results are the NEWEST matches first, cut to limit; window says ' +
      'total (how many matched), returned, truncated (true when more matched than were returned) ' +
      'and total_is_lower_bound (true when the total could not be sized exactly — a tags_any ' +
      'union, or an unrouted search that matched more than one page — and truncated is then ' +
      'true too). summary: true returns counts instead of cards (not with lane: unrouted): total and ' +
      'by_stage, plus by_tag for the tags you name in summary_tags. Read-only. Where the board ' +
      'cannot show it applied a filter, the call is REFUSED (422) rather than answered with a ' +
      'count of something else. A board fault that cannot clear (the bridge token revoked/rotated, ' +
      'or its scope too narrow to read) is REFUSED (422) naming the INSTALL fault — do not retry ' +
      'it; tell your operator.',
    inputSchema: {
      type: 'object',
      properties: {
        tags_all: {
          type: 'array',
          items: { type: 'string' },
          minItems: 1,
          description: 'Cards carrying EVERY one of these tags (each matched exactly).',
        },
        tags_any: {
          type: 'array',
          items: { type: 'string' },
          minItems: 1,
          description:
            'Cards carrying AT LEAST ONE of these tags (each matched exactly). Costs one board ' +
            'read per tag. Cannot be combined with summary when it names more than one tag.',
        },
        stage: {
          type: 'array',
          items: { anyOf: [{ type: 'integer' }, { type: 'string' }] },
          minItems: 1,
          description:
            'Cards in any of these columns — each a numeric stage id or a stage name (matched ' +
            'case-insensitively; a name matching two columns is refused).',
        },
        pr_number: {
          type: 'integer',
          minimum: 1,
          description:
            'Cards tracking this pull-request number (any repo — each card carries source and ' +
            'pr_url to tell them apart). Live cards only: refused with include_archived.',
        },
        name_contains: {
          type: 'string',
          description: 'Cards whose name contains this text (the board\'s own match; no double quote).',
        },
        updated_since: {
          type: 'string',
          description: 'Cards updated on or after this DATE, YYYY-MM-DD (the board compares dates, not times).',
        },
        include_archived: {
          type: 'boolean',
          description: 'Also search archived cards; each card then carries archived: true or false.',
        },
        lane: {
          type: 'string',
          enum: ['mine', 'any', 'none', 'unrouted'],
          description:
            'mine = your own swimlane, none = cards in no lane, any = every lane (default), ' +
            'unrouted = unassigned cards in no lane or in no home lane of an agent on this bridge.',
        },
        summary: {
          type: 'boolean',
          description: 'Return counts (total, by_stage, and by_tag for summary_tags) and no cards.',
        },
        summary_tags: {
          type: 'array',
          items: { type: 'string' },
          minItems: 1,
          description: 'With summary: true, also count the matches carrying each of these tags.',
        },
        fields: {
          type: 'array',
          items: {
            type: 'string',
            enum: ['id', 'name', 'stage', 'stage_id', 'position', 'swimlane_id', 'tags', 'assigned_user_id', 'dl_number', 'pr_number', 'pr_url', 'source', 'updated_at', 'description'],
          },
          minItems: 1,
          description:
            'Which card fields to return. Omit it for every field EXCEPT description. ' +
            'description is opt-in per call: name it here to get each card\'s body (with ' +
            'description_truncated: true when the bridge cut it — never read a cut body as ' +
            'the whole scope). Not with summary.',
        },
        limit: {
          type: 'integer',
          minimum: 1,
          maximum: 200,
          description:
            'How many cards to return, newest first (default 52, at most 200). To see past it, ' +
            'narrow the filters. Not with summary.',
        },
      },
      additionalProperties: false,
    },
  },
  {
    name: 'ci_await',
    description:
      'Tell the bridge you are WAITING for CI on one commit, instead of polling GitHub. When every ' +
      'workflow run GitHub lists for that head SHA that a commit started (event push or ' +
      'pull_request) is terminal (status completed), and every job of each of those runs is completed ' +
      'too (a run can read completed while a job of it still runs), the bridge sends ' +
      'you ONE ci_settled event on this channel, carrying each run\'s workflow, conclusion and url, ' +
      'and forgets the wait. A schedule or workflow_dispatch run on the same SHA neither holds the ' +
      'wait open nor turns it red, and is not listed; ci-read still reports it. ci_settled is NOT ' +
      'a verdict: run ci-read once on the head for green or red. If the runs never all finish (or the bridge never gets to see them) before the wait ' +
      'expires (6 h by default), you get ONE ci_await_expired event instead, with the last read ' +
      'error if a read failed. The wait is YOURS — no argument names a seat. Calling it again for ' +
      'the same head refreshes the wait and reads the runs again (not within the read cooldown). ' +
      'It reads the runs once now — except within the read cooldown (read_skipped: cooldown), ' +
      'while GitHub rate-limits the head (rate_limited), while a 401 or 403 waits for its ' +
      'confirming read a minute later (unreadable_unconfirmed), or once YOUR registrations have used ' +
      'this hour\'s read budget (seat_read_limited); then state stays waiting, the wait is still ' +
      'stored, retry_not_before says when a read is possible again, and the bridge\'s own sweep ' +
      'or the run\'s completion settles it. Otherwise, if ' +
      'they have already all finished, ci_settled is sent immediately (state: settled). A head ' +
      'with no runs a commit started yet keeps waiting. A repo this bridge receives no GitHub events for is ' +
      'REFUSED (reason repo_not_received) — do NOT poll there: tell your operator, who wires the ' +
      'repo\'s webhook to this bridge or tells you the repo is not covered. A repo this bridge\'s ' +
      'operator declared to have no CI is REFUSED (reason repo_not_ci) — there is nothing to wait ' +
      'for; do not poll there. A repo this bridge\'s GitHub ' +
      'token cannot read (GitHub answers 404, or no token) is REFUSED (reason repo_unreadable; ' +
      'your wait on that head is not kept, and the message names the fix for your operator); a 401 ' +
      'or 403 is not refused on one read. If a later read finds the repo unreadable (a 401 or 403 ' +
      'only when a second read a minute later agrees), you get ONE ci_await_unreadable event ' +
      'instead of waiting for the expiry. If CI has not finished by the repo\'s normal CI time ' +
      '(overdue_at in the answer — derived from the repo\'s recent heads, or set with ' +
      'overdue_after_seconds), you get ONE ci_await_overdue event and the wait stays: that event, ' +
      'not polling, is your cue to run ci-read once. When a job of one of those runs fails first, you ' +
      'may get ONE ci_red event naming it and the wait stays: an early notice to start on the fix, NOT a verdict ' +
      '(other jobs may still be running, and a job allowed to fail sends it too). No ci_red does not ' +
      'mean nothing failed. Until an event arrives, wait. A workflow that only starts ' +
      'after the others finish (on: workflow_run) is not counted, so ci_settled does not wait for ' +
      'it; ci-read then reports it.',
    inputSchema: {
      type: 'object',
      properties: {
        repo: {
          type: 'string',
          description: 'The GitHub repository, as owner/name.',
        },
        head_sha: {
          type: 'string',
          description:
            'The FULL 40-character commit SHA to wait on (git rev-parse <ref>). An abbreviated SHA ' +
            'is refused: GitHub matches runs on the full SHA only.',
        },
        pr: {
          type: 'integer',
          minimum: 1,
          description: 'Optional: the pull request number, carried back in the events. Omit it when there is none.',
        },
        overdue_after_seconds: {
          type: 'integer',
          minimum: 60,
          maximum: 604800,
          description:
            'Optional: your own overdue deadline, in seconds from this call (60 to 604800). Omit it to ' +
            'take the repo\'s normal CI time, derived from its recent heads.',
        },
      },
      required: ['repo', 'head_sha'],
      additionalProperties: false,
    },
  },
  {
    name: 'ci_await_cancel',
    description:
      'Stop waiting for CI on one commit: removes YOUR OWN ci_await on that head, so no ci_settled, ' +
      'ci_await_unreadable, ci_await_expired, ci_await_overdue or ci_red is sent for it. cancelled: true also stops the ' +
      'per-commit summary ci_settled for that commit: you get no further ci_settled for it from either sender, ' +
      're-runs included, until you call ci_await on it again. Answers cancelled: false when you had ' +
      'no wait there (never registered, already ended, or only another seat waits on it) — safe to ' +
      'call unconditionally. No argument names a seat.',
    inputSchema: {
      type: 'object',
      properties: {
        repo: {
          type: 'string',
          description: 'The GitHub repository, as owner/name.',
        },
        head_sha: {
          type: 'string',
          description: 'The FULL 40-character commit SHA the wait was registered on.',
        },
      },
      required: ['repo', 'head_sha'],
      additionalProperties: false,
    },
  },
];

// The bridge tools this launch advertises: the served set ∩ TOOL_DEFINITIONS (card#11283 /
// DL-462). Resolved ONCE, before INSTRUCTIONS and the Server, from channel-lib's
// `resolveServedTools`: the served-tools cache a background update check wrote (this launch's or
// an earlier one's), else the env rule. The bridge is NOT asked here (DL-476): a door that is slow
// under a saturated host must never hold Claude Code's MCP connect window open. Only on a seat
// whose environment turns the tools on and names a transport: an explicit BRIDGE_CHANNEL_TOOLS=0
// still lists none. The bridge enforces the same set (`not_served`), so a fallback can only ever
// advertise a tool that refuses — never grant one.
function resolveAdvertisedTools() {
  if (!ENV_TOOLS_ON) {
    return { tools: [], source: 'board tools are off in this environment' };
  }
  const transport = boardToolsTransport(process.env);
  if (transport.kind !== 'ssh' && transport.kind !== 'http') {
    return { tools: TOOL_DEFINITIONS, source: 'the env rule: no usable board-tools transport to ask' };
  }
  const root = process.env.AWB_CLIENT_ROOT;
  const { served, source } = resolveServedTools({
    launchId: process.env.AWB_LAUNCH_ID,
    cache: root ? readServedToolsCache(root) : null,
  });
  return { tools: served === null ? TOOL_DEFINITIONS : TOOL_DEFINITIONS.filter((tool) => served.includes(tool.name)), source };
}

const ADVERTISED = resolveAdvertisedTools();
const BRIDGE_TOOLS = ADVERTISED.tools;
const TOOLS_ENABLED = BRIDGE_TOOLS.length > 0;
// Only CI tools, no board tool: an implementation seat (a scope-less block, DL-461). Its
// instructions must not tell it it has board tools — it has none.
const CI_TOOLS_ONLY = TOOLS_ENABLED && BRIDGE_TOOLS.every((tool) => tool.name.startsWith('ci_'));

// The tools MCP capability + the tools/list and tools/call handlers come on when EITHER
// tool family is advertised — the two gates are independent.
const ADVERTISE_ANY_TOOL = TOOLS_ENABLED || CLEAR_CONTEXT_ENABLED;

// LOCAL-EXEC self-management tool (card 5089). NOT part of TOOL_DEFINITIONS — those are
// proxied to the bridge; this one is spawned locally and never leaves the host. The
// description carries the operational guardrails as usage guidance for the model.
const CLEAR_CONTEXT_TOOL = {
  name: 'clear_context',
  description:
    "Clear THIS agent's context to save tokens. Run it as the FINAL ACTION of a turn, " +
    'AFTER you have committed your work and posted any handoff/status. NEVER call it ' +
    'mid-task, with uncommitted work, or while a human message is unanswered or queued. ' +
    'It EXECUTES a clear you have ALREADY DECIDED on — it does not decide for you. ' +
    'Local-exec only (never proxied to the bridge); it returns immediately and the clear ' +
    'terminates this session. No arguments.',
  inputSchema: { type: 'object', properties: {}, additionalProperties: false },
};

// The per-uid + per-server-name default is entry.mjs's channelSocketPath. Multi-agent
// operators get distinct paths automatically when they set distinct BRIDGE_CHANNEL_NAME
// per agent (the same string that's used as the .mcp.json key AND the
// <channel source="..."> attribute the model routes on).
const SERVER_PORT = Number(process.env.BRIDGE_CHANNEL_PORT || 8788);
const SERVER_HOST = '127.0.0.1';
const SOCKET_PATH = channelSocketPath(process.env);

// A bind failure exits the process with a stderr message Claude Code SWALLOWS
// (it does not surface MCP-server startup stderr), so a session whose connector
// loses the bind race comes up DEAF to live-wake invisibly. Leave a VISIBLE
// marker file in addition to stderr (FR #2444). The connector that SUCCESSFULLY
// binds owns the channel and clears any stale marker, so the signal reflects the
// current holder, not a week-old failure.
//
// Transport-aware path: the UNIX marker is the socket's sibling `<socket>.FAILED`
// — the path `bridge:check` derives from the agent's `channel.socket`. The HTTP
// marker is keyed by name+port (never masquerading as a socket failure); the
// launcher surfaces it on the agent host, and `bridge:check` does too when run
// there (best-effort) while its cross-host signal is the liveness probe of the
// loopback/tunnel port. Base dir: $XDG_RUNTIME_DIR when set (Linux), else
// os.tmpdir() — $TMPDIR or /tmp on Linux/macOS, %TEMP% on Windows — so the
// Windows launcher's $env:TEMP lookup and this path agree (a literal '/tmp'
// would resolve to C:\tmp under Node on Windows and never match). The path is
// entry.mjs's failureMarkerPath — ONE definition, because entry.mjs writes the same
// marker when no release can be started.
function markerPath() {
  return failureMarkerPath(process.env);
}

function writeFailureMarker(reason) {
  try {
    fs.writeFileSync(
      markerPath(),
      `${new Date().toISOString()} pid=${process.pid} ${SERVER_NAME}: ${reason}\n`,
      { mode: 0o600 },
    );
  } catch {
    // Best-effort — the stderr message is still emitted regardless.
  }
}

function clearFailureMarker() {
  try {
    fs.rmSync(markerPath(), { force: true });
  } catch {
    // Best-effort.
  }
}

// Startup config-validation refusals all share the same failure contract: leave
// a `.FAILED` marker (Claude Code swallows this server's startup stderr, so a
// bare exit is invisibly deaf to live-wake — FR #2444), emit the operator-facing
// stderr line, then exit non-zero. Route every refuse-and-exit site through here
// so no site can drift back to a marker-less exit. `advice` is the optional,
// site-specific remedy appended to the stderr line.
function refuseDeaf(reason, { advice } = {}) {
  writeFailureMarker(reason);
  console.error(`[${SERVER_NAME}] ${reason}${advice ? ` ${advice}` : ''}`);
  process.exit(2);
}

// THE ONE EADDRINUSE BODY — both transports, the marker AND the stderr line.
//
// ⭐ IT ENUMERATES; IT DOES NOT PICK. All this process measured is that the address
// would not bind. Naming one cause ("another session holds the channel") is a claim
// it cannot establish, and it was wrong on the case that was actually measured
// (roundtable #420: the holder was THIS session's own previous channel server, still
// running after `provision-board-tools.py --role b` rewrote `.mcp.json`). Telling
// that operator to "close the duplicate session" sends them after a session that
// does not exist. A bind-time connect-probe could discriminate (1) from (2) from
// (3); it is deliberately not here, so the honest form is the list plus every
// remedy, and the reader decides which one they are in.
//
// ⚠ ONE LINE, NO EMBEDDED NEWLINE. `bridge:check` interpolates this body into a
// single check finding (`ChannelTransportCheck`), and the launcher `sed`s it into
// its own warning block — a second line renders as an orphan there.
//
// No `transport` parameter, by design: the body is identical for unix and http, and
// `addr` already says which one this is. Cause (3) is marked `[unix only]` in the
// text rather than branched, so the two transports cannot drift apart.
// ⛔ THE TOKEN `/mcp reconnect` MUST STAY IN ONE LITERAL. Splitting it across the `+`
// boundary drops this file out of ActivationPhraseLockstepTest's census silently — the
// phrase may then drift with nothing red. Splitting the rest of the phrase is safe (the
// file stays a carrier and reds as an offender).
function unbindableReason(addr) {
  return (
    `EADDRINUSE binding ${addr} — not bindable. Causes include: ` +
    `(1) this session's previous channel server after re-provisioning ` +
    `(/mcp reconnect does not stop the previous channel server — restart the session); ` +
    `(2) another Claude Code session or another process holding it ` +
    `(close it, or set BRIDGE_CHANNEL_PORT / BRIDGE_CHANNEL_SOCKET); ` +
    `(3) [unix only] a leaked socket file — or any other file — occupying the path, ` +
    `with no listener (rm it only if you are sure no server is running). ` +
    `THIS Claude Code session is deaf to live-wake until then.`
  );
}

if (TRANSPORT === 'unix' && !SOCKET_PATH) {
  // markerPath() falls to its non-unix branch here (SOCKET_PATH is falsy), and
  // XDG_RUNTIME_DIR is necessarily unset in this state (it's the only reason
  // channelSocketPath() returned null), so the marker resolves to
  // os.tmpdir()/…http-<port>.FAILED — %TEMP% on Windows, where the launcher
  // looks. Write it so a misconfigured Windows seat isn't silently deaf (FR #2444).
  const remedy =
    process.platform === 'win32'
      ? `On Windows, Node rejects a filesystem socket path (EACCES on bind), so BRIDGE_CHANNEL_SOCKET ` +
        `is not a usable remedy here — set BRIDGE_CHANNEL_TRANSPORT=http to use the loopback HTTP listener instead.`
      : `Set BRIDGE_CHANNEL_SOCKET to an absolute path under a directory you own (mode 0700 preferred), ` +
        `or export XDG_RUNTIME_DIR, or set BRIDGE_CHANNEL_TRANSPORT=http to use the HTTP listener instead.`;
  refuseDeaf(
    `BRIDGE_CHANNEL_TRANSPORT=unix but BRIDGE_CHANNEL_SOCKET and XDG_RUNTIME_DIR are both unset — ` +
      `no socket path could be resolved, so THIS Claude Code session is deaf to live-wake`,
    { advice: remedy },
  );
}

if (TRANSPORT !== 'unix' && TRANSPORT !== 'http') {
  refuseDeaf(
    `BRIDGE_CHANNEL_TRANSPORT must be 'unix' (default) or 'http' (got '${TRANSPORT}') — ` +
      `THIS Claude Code session is deaf to live-wake`,
  );
}

// The board-tools transport is single-valued per seat (v1). This refuse runs
// UNCONDITIONALLY — OUTSIDE the TOOLS_ENABLED guard (DR2-5) — so a
// BRIDGE_CHANNEL_TOOLS=0 seat with both env vars set is still caught, not silently
// skipped past the advertise gate.
if (boardToolsTransport(process.env).kind === 'conflict') {
  refuseDeaf(
    `BRIDGE_TOOLS_SSH_TARGET and BRIDGE_TOOLS_ENDPOINT are both set — ` +
      `choose exactly ONE board-tools transport (single-valued per seat) — ` +
      `THIS Claude Code session is deaf to live-wake`,
  );
}

// What this launch's client update did (card#10568, design §3.4): entry.mjs writes
// <AWB_CLIENT_ROOT>/state.json for the launch before it imports this server, and one
// INSTRUCTIONS line says so when the state is not `current`. Read once, here — fixed for
// the session. A server started any other way has no AWB_CLIENT_ROOT and says nothing.
function readClientUpdateState(root) {
  try {
    return JSON.parse(fs.readFileSync(path.join(root, 'state.json'), 'utf8'));
  } catch (err) {
    return { unreadable: err && err.message ? err.message : String(err) };
  }
}

const CLIENT_UPDATE_LINE = process.env.AWB_CLIENT_ROOT
  ? clientUpdateInstruction(readClientUpdateState(process.env.AWB_CLIENT_ROOT), {
      launchId: process.env.AWB_LAUNCH_ID,
      root: process.env.AWB_CLIENT_ROOT,
    })
  : null;

const INSTRUCTIONS = [
  ...(CLIENT_UPDATE_LINE ? [CLIENT_UPDATE_LINE] : []),
  ...(CHANNEL_REFUSED ? [`NO channel event reaches this session: ${CHANNEL_REFUSED}.`] : []),
  `Events from the agent-webhook-bridge arrive as <channel source="${SERVER_NAME}" kind="..." target_id="...">.`,
  'The body is JSON: {"intent": {kind, subject_id, summary, payload, ...}}; the kind and target_id attributes are copied from it (target_id is intent.subject_id) and are absent when a body carries no intent.',
  'These channel EVENTS are one-way notifications: read them and act — no reply is sent back through the event.',
  'kind identifies what happened upstream (e.g. new_card, column_move, content_edit); target_id names the resource the event is about; summary describes the event in prose; payload carries kind-specific data.',
  ...(BURST_WINDOW.ms > 0
    ? [
        `When more events on one thread (same target_id) arrive within ${BURST_WINDOW.ms / 1000} seconds of its first, the first arrives alone and the rest arrive together as ONE event when those seconds are up:`,
        'its batch_count attribute is set, its kind attribute lists each kind once (comma-separated), and its body is',
        '{"batch": {count, window_seconds}, "events": [{"intent": {...}}, ...]} — each element is one event\'s whole body; read every one.',
      ]
    : []),
  ...(CI_TOOLS_ONLY
    ? [
        `This server ALSO exposes request/response CI tools for YOUR channel identity: ${BRIDGE_TOOLS.map((tool) => tool.name).join(', ')} —`,
        'call ci_await to be told when CI on a commit finishes instead of polling GitHub, and ci_await_cancel to stop waiting (each tool\'s own description says what it does).',
        'No board tool is served to this agent.',
      ]
    : []),
  ...(TOOLS_ENABLED && !CI_TOOLS_ONLY
    ? [
        `This server ALSO exposes request/response board tools scoped to YOUR channel identity: ${BRIDGE_TOOLS.map((tool) => tool.name).join(', ')} —`,
        'call them to see, capture, fix or annotate board work without a kanban token (each tool\'s own description says what it does);',
        'never mint a second card to say the first is wrong — correct it, or comment on it;',
        'every write is confined by the bridge to your own board, and each tool\'s description states its scope.',
      ]
    : []),
  ...(CLEAR_CONTEXT_ENABLED
    ? [
        'This server ALSO exposes clear_context — a LOCAL self-management tool that clears THIS',
        "agent's own context to save tokens. Call it ONLY as the final action of a turn, after you",
        'have committed work and posted any handoff; never mid-task or with a human message unanswered.',
      ]
    : []),
].join(' ');

const capabilities = { experimental: { 'claude/channel': {} } };
if (ADVERTISE_ANY_TOOL) {
  capabilities.tools = {};
}

const mcp = new Server(
  { name: SERVER_NAME, version: HANDSHAKE_VERSION },
  {
    capabilities,
    instructions: INSTRUCTIONS,
  },
);

// Register the tools surface BEFORE connect so the capability and its handlers
// are live from the first request. A structured refusal (not a thrown error)
// names the activating config when the bridge endpoint/bearer is half-set, so a
// caller reaching a partially-configured install gets an actionable message.
// `scrubSnippet` + `relayBridgeResponse` (the credential-scrubbing relay contract)
// are pure — they live in ./channel-lib.mjs and are imported at the top of this file.

// SSH-forced-command transport: one round trip through channel-lib's sshRoundTrip (the
// same primitive the updater uses), relayed as a tool result. The child's stdout is
// CAPTURED, never inherited — this server's OWN stdout is the MCP JSON-RPC frame channel.
async function callToolOverSsh(payload) {
  const r = await sshRoundTrip({
    target: TOOLS_SSH_TARGET,
    key: TOOLS_SSH_KEY,
    port: TOOLS_SSH_PORT,
    input: payload,
    deadlineMs: TOOLS_SSH_DEADLINE_MS,
    stderrLimit: SSH_STDERR_CAPTURE_LIMIT,
    // The RAW stream stays diagnostics-only — never mixed into the tool result; only the
    // scrubbed, bounded head can reach a caller, and only on a failed leg (card#7709).
    // `console.error` reaches the MCP client's server log, not a surface the agent reads.
    onStderr: (text) => console.error(`[${SERVER_NAME}] ssh ${TOOLS_SSH_TARGET} stderr: ${text.trimEnd()}`),
  });
  if (r.failure) {
    // One error shape for every ssh failure (spawn, child error, deadline) — the isError
    // result the parse-failure/relay path yields.
    return { isError: true, content: [{ type: 'text', text: r.failure.message }] };
  }
  const captured = r.stderrHead.trim();
  // `code` is null when the child died on a signal, so it is reported as one rather than
  // as `exited null` (a wrong-but-specific cause is worse than an honest one).
  const how = r.code === null ? `ssh was killed by ${r.killSignal}` : `ssh exited ${r.code}`;
  return relayBridgeResponse(
    r.stdout,
    r.code === 0,
    `ssh ${TOOLS_SSH_TARGET}`,
    r.code === 0 ? '' : `${how}${captured ? `: ${captured}` : ' and wrote nothing to stderr'}`,
  );
}

// HTTP loopback transport: POST the call body with the per-agent bearer. The endpoint reaches the
// tool result only through `redactUrl` — this text lands in the agent's transcript (canon #20).
async function callToolOverHttp(payload, url, token) {
  try {
    const res = await httpRoundTrip({ url, token, body: payload });
    return relayBridgeResponse(res.text, res.ok, redactUrl(url));
  } catch (err) {
    return {
      isError: true,
      content: [
        {
          type: 'text',
          text: `could not reach the bridge tool endpoint ${redactUrl(url)}: ${errorDetail(err)}`,
        },
      ],
    };
  }
}

// LOCAL-EXEC self-management (card 5089): spawn the clear-agent.sh helper DETACHED and
// return once it has started — this NEVER proxies to the bridge (orthogonal to the board tools).
// The clear terminates THIS session, so we do not await the child's end; detached + unref +
// ignored stdio let it outlive this process's stdio pipe. Called-but-not-armed ($STY unset
// or the helper absent) returns a STRUCTURED MCP error, never a silent no-op.
async function handleClearContext() {
  const helper = resolveOnPath(CLEAR_AGENT_HELPER);
  if (!process.env.STY || !helper) {
    const missing = [
      process.env.STY ? null : '$STY is unset (no GNU screen session detected)',
      helper ? null : `${CLEAR_AGENT_HELPER} is not on PATH`,
    ].filter(Boolean);
    return {
      isError: true,
      content: [
        {
          type: 'text',
          text: `clear_context is not armed on this seat: ${missing.join(' and ')}. No clear was run.`,
        },
      ],
    };
  }
  try {
    const child = spawn(helper, [], { detached: true, stdio: 'ignore' });
    // A failed spawn is an `error` EVENT, not a throw, and with no listener it ends this process.
    await once(child, 'spawn');
    child.unref();
  } catch (err) {
    return {
      isError: true,
      content: [
        {
          type: 'text',
          text: `clear_context could not spawn ${helper}: ${err && err.message ? err.message : err}`,
        },
      ],
    };
  }
  return {
    content: [
      {
        type: 'text',
        text: `clear_context: spawned ${helper} (detached) — this session will be cleared momentarily.`,
      },
    ],
  };
}

if (ADVERTISE_ANY_TOOL) {
  mcp.setRequestHandler(ListToolsRequestSchema, async () => ({
    tools: [
      ...BRIDGE_TOOLS,
      ...(CLEAR_CONTEXT_ENABLED ? [CLEAR_CONTEXT_TOOL] : []),
    ],
  }));

  mcp.setRequestHandler(CallToolRequestSchema, async (request) => {
    const toolName = request.params.name;

    // clear_context is LOCAL-EXEC and orthogonal to the board tools — branch BEFORE the
    // bridge proxy (ssh/http) so it never leaves this host, even when board tools are on.
    // Handled unconditionally (not gated on CLEAR_CONTEXT_ENABLED) so a not-armed call
    // gets the structured "not armed" error instead of being proxied as a board tool.
    if (toolName === 'clear_context') {
      return await handleClearContext();
    }

    // Past here it's a board tool. If board tools are not enabled on this seat, only
    // clear_context was advertised, so any other name is unknown — never proxy it.
    if (!TOOLS_ENABLED) {
      return {
        isError: true,
        content: [{ type: 'text', text: `unknown tool '${toolName}'` }],
      };
    }

    const args = request.params.arguments || {};
    // ⚑ THE KEY IS OMITTED, NEVER SENT AS null, when this server could not read its own
    // manifest. "Not reported" is the ABSENCE of the key on the bridge side — every client
    // predating this field produces exactly that shape — and a null would be a second
    // spelling of one state, which is the read-time fork the bridge should never have to
    // handle.
    // `launch` follows the same rule: omitted, never null, for a server entry.mjs did not
    // start (card#10568).
    const payload = JSON.stringify({
      tool: toolName,
      args,
      ...(CLIENT_VERSION === null ? {} : { client_version: CLIENT_VERSION }),
      ...(LAUNCH === null ? {} : { launch: LAUNCH }),
    });

    // Guard branches on the TRANSPORT (DR2-5), not on a bearer: the ssh transport
    // carries no bearer, so `!token` must not gate it.
    const transport = boardToolsTransport(process.env);
    if (transport.kind === 'ssh') {
      return await callToolOverSsh(payload);
    }

    if (transport.kind === 'invalid') {
      return { isError: true, content: [{ type: 'text', text: `${transport.why}. No call was made to the bridge.` }] };
    }

    if (transport.kind !== 'http') {
      const { missing } = transport;
      return {
        isError: true,
        content: [
          {
            type: 'text',
            text:
              `board tools are advertised (BRIDGE_CHANNEL_TOOLS=1) but not fully configured on this ` +
              `channel server: set ${missing.join(' and ')}. No call was made to the bridge.`,
          },
        ],
      };
    }

    // Dumb pipe: forward {tool, args, client_version} verbatim, no retry, no board logic.
    // Still a dumb pipe with the third key: `client_version` is this server's own manifest
    // version (read once, above), NOT anything derived from the call — no board logic, no
    // retry, and nothing about the request influences it.
    return await callToolOverHttp(payload, transport.url, transport.token);
  });
}

await mcp.connect(new StdioServerTransport());

const TRANSPORT_AT_START = boardToolsTransport(process.env);
if (TOOLS_ENABLED && TRANSPORT_AT_START.kind === 'invalid') {
  console.error(`[${SERVER_NAME}] board tools are listed, but every call will be refused: ${TRANSPORT_AT_START.why}`);
} else if (TOOLS_ENABLED) {
  const target = TOOLS_SSH_TARGET
    ? `ssh:${TOOLS_SSH_TARGET}`
    : TOOLS_ENDPOINT ? redactUrl(TOOLS_ENDPOINT) : '(BRIDGE_TOOLS_ENDPOINT unset)';
  const why =
    CHANNEL_TOOLS_ENV === '1'
      ? 'BRIDGE_CHANNEL_TOOLS=1'
      : TOOLS_SSH_TARGET
        ? 'ssh target present (default-on)'
        : 'endpoint+bearer present (default-on)';
  console.error(
    `[${SERVER_NAME}] board tools ENABLED (${why}) — advertising ${BRIDGE_TOOLS.map((tool) => tool.name).join(', ')} from ${ADVERTISED.source}; proxying tools/call to ${target}`,
  );
} else if (ENV_TOOLS_ON) {
  console.error(`[${SERVER_NAME}] no bridge tool advertised: ${ADVERTISED.source}`);
}

if (BURST_WINDOW.error !== null) {
  console.error(`[${SERVER_NAME}] ${BURST_WINDOW.error}`);
}
console.error(
  BURST_WINDOW.ms > 0
    ? `[${SERVER_NAME}] burst window ${BURST_WINDOW.ms / 1000} s: later events on a thread within it are batched`
    : `[${SERVER_NAME}] burst window off: every event is forwarded alone`,
);

if (CLEAR_CONTEXT_ENABLED) {
  console.error(
    `[${SERVER_NAME}] clear_context ENABLED (local-exec; $STY set + ${CLEAR_AGENT_HELPER} on PATH)`,
  );
}

// Adding a `meta` key: use only `[A-Za-z0-9_]` in its name. Claude Code silently drops a key
// containing any other character; values can be arbitrary strings.

// `deriveMeta` (envelope → meta parsing) is pure — it lives in ./channel-lib.mjs
// and is imported at the top of this file.

// ⭐ THE DECLARE LEG (canon #7): THIS TRANSPORT CARRIES NO DELIVERY RECEIPT, AND THE 202
// SAYS SO ON THE WIRE. `mcp.notification()` resolves once the notification has been
// WRITTEN to the stdio transport; nothing in the notification contract reports back
// whether the Claude Code session on the far end ingested it, and this server has no
// other channel to learn that from. So a 202 here means ACCEPTED BY TRANSPORT, never
// `delivered` — and whether a session that is mid-turn sees the notification at its next
// turn boundary or never sees it at all is NOT ESTABLISHED, so this server claims
// neither. The declaration goes out on every surface that has its own reader, and each is
// DERIVED from the constants below rather than restated — so the surface set is whatever
// `grep -nE 'DELIVERY_RECEIPT_HEADER|ACCEPTED_UNCONFIRMED' <this file>` returns, never a
// number written here that the next surface added would falsify. Today the readers are: the
// HEADER is what the bridge parses (App\Bridge\Handlers\ChannelPushHandler reads it and
// reports what this end declared, or that this end declared nothing), and the BODY is
// what an operator sees running the README's curl smoke test. A comment alone would not
// do: it lives in a repo the bridge cannot read and the operator is not standing in.
const DELIVERY_RECEIPT_HEADER = 'X-Channel-Delivery-Receipt';
const NO_DELIVERY_RECEIPT = 'none';
const ACCEPTED_UNCONFIRMED =
  'forwarded — accepted by transport (unconfirmed): written to the stdio transport, ' +
  'which returns no receipt that the session received it';
// A held event is answered at once too, with the same receipt declaration: it is written later,
// in its thread's batch, and that write carries no receipt either.
const BATCH_HEADER = 'X-Channel-Batch';

function notify(params) {
  return mcp.notification({ method: 'notifications/claude/channel', params });
}

// A batch write that fails means the stdio transport is gone; the held intents stay in the
// bridge's inbox (every one the window holds was staged there before it was pushed).
const burst = new BurstWindow({
  windowMs: BURST_WINDOW.ms,
  emit: notify,
  onError: (err, notification) =>
    console.error(
      `[${SERVER_NAME}] a batch of ${notification.meta.batch_count} held event(s) on target_id ${notification.meta.target_id} ` +
        `could not be written to the channel: ${err && err.message ? err.message : err}; the bridge's inbox still holds them`,
    ),
});

// Well above the bridge's own limit for a webhook (BRIDGE_MAX_BODY_BYTES, 1 MiB by default), since
// the intent built from one adds its own fields and JSON escapes.
const MAX_BODY_BYTES = 8 * 1024 * 1024;
// The names the bridge accepts for a loopback endpoint. Any port: an SSH tunnel may map it.
const LOOPBACK_HOST = /^(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$/i;

const server = http.createServer((req, res) => {
  const refuse = (status, reason) => {
    res.writeHead(status, { 'Content-Type': 'text/plain', Connection: 'close' });
    res.end(reason);
  };
  if (req.method !== 'POST' && req.method !== 'PUT' && req.method !== 'PATCH') {
    refuse(405, 'method not allowed');
    return;
  }
  // A browser sends Origin with every cross-site write; the bridge never does. The Host check is for
  // a page whose own name was pointed at 127.0.0.1.
  if (req.headers.origin !== undefined) {
    refuse(403, 'requests from a web page are not accepted');
    return;
  }
  if (TRANSPORT === 'http' && !LOOPBACK_HOST.test(req.headers.host || '')) {
    refuse(403, 'the Host header must be 127.0.0.1, localhost or [::1]');
    return;
  }

  if (SHARED_TOKEN) {
    const auth = req.headers['authorization'] || '';
    if (auth !== `Bearer ${SHARED_TOKEN}`) {
      refuse(401, 'unauthorized');
      return;
    }
  }

  const chunks = [];
  let size = 0;
  req.on('data', (c) => {
    size += c.length;
    if (size <= MAX_BODY_BYTES) {
      chunks.push(c);
    } else if (!res.headersSent) {
      chunks.length = 0;
      refuse(413, `the body is larger than ${MAX_BODY_BYTES} bytes`);
    }
  });
  req.on('end', async () => {
    if (res.headersSent) {
      return;
    }
    const body = Buffer.concat(chunks).toString('utf8');
    const offered = burst.offer(body);
    if (offered.held) {
      res.writeHead(202, {
        'Content-Type': 'text/plain',
        [DELIVERY_RECEIPT_HEADER]: NO_DELIVERY_RECEIPT,
        [BATCH_HEADER]: 'held',
      });
      res.end(
        `held for batching — not yet written: it goes to the stdio transport in this thread's one batched ` +
          `notification within ${Math.ceil(offered.closesInMs / 1000)} s, unconfirmed like every other`,
      );
      return;
    }
    try {
      await notify({ content: body, meta: deriveMeta(body) });
      res.writeHead(202, {
        'Content-Type': 'text/plain',
        [DELIVERY_RECEIPT_HEADER]: NO_DELIVERY_RECEIPT,
      });
      res.end(ACCEPTED_UNCONFIRMED);
    } catch (err) {
      // A throw here means the write itself failed — typically the stdio transport is
      // gone (Claude Code session closed). The bridge's channel_push raises on any
      // non-2xx and records the throw as a best-effort handler note beside an otherwise
      // completed dispatch; it does NOT retry, and no drain exists on this path, so this
      // 503 is a REPORT and not a request to redeliver. Its counterpart is the 202
      // above: the two together say the write happened or it did not, and neither says
      // anything about what the session did with it.
      res.writeHead(503, { 'Content-Type': 'text/plain' });
      res.end(`channel transport closed: ${err && err.message ? err.message : err}`);
    }
  });
});

// Lifecycle cleanup. The UNIX socket is a filesystem-pathname AF_UNIX socket, so
// a leftover file makes the NEXT direct bind() fail EADDRINUSE on Linux even with
// no listener behind it — which the launcher's stale-socket guard recovers from,
// but only after a <socket>.FAILED marker that misreads as a live concurrency
// collision. Node only runs the SIGTERM handler's cleanup by default, so terminal
// close (SIGHUP), Ctrl-C (SIGINT), and parent-pipe close (stdin EOF) leak the
// socket. Route every ordinary-quit path through one idempotent shutdown that
// unlinks explicitly. SIGKILL / hard crash can't run this — that's exactly what
// the launcher's stale-socket guard + the marker backstop are for (DL-154/155/157).
let cleanedUp = false;
let bound = false; // true once WE own the socket (set in the unix listen callback)
let updateChecks = null; // startUpdateChecks' handle, once the updater has loaded
// `flush` is for a quit that leaves the stdio transport up (a signal): held batches are written
// first, bounded by FLUSH_DEADLINE_MS. A quit that follows the transport closing cannot write them;
// the bridge's inbox holds those intents.
const FLUSH_DEADLINE_MS = 2000;
function shutdown(code, { flush = false } = {}) {
  if (cleanedUp) {
    return;
  }
  cleanedUp = true;
  const writes = flush ? burst.flushAll() : [];
  updateChecks?.stop();
  try {
    server.close();
  } catch {
    // never listened / already closed
  }
  // Explicit synchronous unlink: server.close() drains open connections and
  // unlinks ASYNCHRONOUSLY, but process.exit() below is synchronous — so on a
  // SIGTERM with an in-flight bridge connection the process can exit before
  // close()'s unlink runs (the FR's "clean path" race). unlinkSync removes it
  // deterministically. Gated on `bound` so a signal during the EADDRINUSE
  // failure window never removes a stale socket we didn't create.
  if (TRANSPORT === 'unix' && SOCKET_PATH && bound) {
    try {
      fs.unlinkSync(SOCKET_PATH);
    } catch {
      // best-effort: already gone
    }
  }
  if (writes.length === 0) {
    process.exit(code);
  }
  Promise.race([Promise.allSettled(writes), new Promise((resolve) => setTimeout(resolve, FLUSH_DEADLINE_MS))]).then(() =>
    process.exit(code),
  );
}

// The background update check (card#11760, DL-476): once this server is listening, ask the bridge
// what it offers and STAGE a newer release for the next launch to install — and again every
// AWB_CLIENT_RECHECK_HOURS while it runs (card#11787), so a release published mid-session is
// staged and one restart runs it. It runs outside the MCP connect window, one check at a time, and
// it never switches the release this session runs. Only for a server entry.mjs started (the client
// root and a launch identity are set); a check that cannot run is said on stderr and costs this
// session nothing.
function startBackgroundUpdate() {
  const root = process.env.AWB_CLIENT_ROOT;
  if (!root || launchIdentity(process.env) === null) {
    return;
  }
  import('./client-update.mjs')
    .then((updater) => {
      const interval = updater.recheckIntervalMs(process.env);
      if (interval.error !== null) {
        console.error(`[${SERVER_NAME}] client update (background): ${interval.error}`);
      }
      if (!cleanedUp) {
        updateChecks = updater.startUpdateChecks({ root, launchId: process.env.AWB_LAUNCH_ID, env: process.env, intervalMs: interval.ms });
      }
    })
    .catch((err) => console.error(`[${SERVER_NAME}] client update (background): the check could not run: ${err && err.message ? err.message : err}`));
}

if (TRANSPORT === 'unix') {
  // Bind directly. On EADDRINUSE, refuse to start with an operator-actionable
  // message — no auto-unlink, no liveness-probe race. The message ENUMERATES the
  // causes rather than naming one — see unbindableReason(); "two concurrent
  // sessions on the same path" is only one of them, and not the measured one.
  server.on('error', (err) => {
    if (err && err.code === 'EADDRINUSE') {
      refuseDeaf(unbindableReason(`unix:${SOCKET_PATH}`));
    }
    // Any other bind error (notably the EACCES Win32 throws for a filesystem
    // socket path) would otherwise die on the bare throw below with no marker,
    // leaving a Windows seat silently deaf to live-wake. Capture err.code +
    // err.message so the real cause is diagnosable (FR #2444). markerPath()
    // resolves to <socket>.FAILED, a sibling of the path we failed to bind.
    writeFailureMarker(
      `failed to bind unix:${SOCKET_PATH} (${err && err.code ? err.code : 'unknown'}: ` +
        `${err && err.message ? err.message : err}) — THIS Claude Code session is deaf to live-wake`,
    );
    throw err;
  });
  // Set umask BEFORE listen() so the socket file is created with the
  // restricted perms atomically — closes the chmod race window where
  // the socket would briefly be world-readable/connectable between
  // listen() succeeding and a follow-up chmod call. Restored once
  // listening, so later file ops aren't affected; a failed bind ends the
  // process in the 'error' handler above.
  const previousUmask = process.umask(0o077);
  server.listen(SOCKET_PATH, () => {
    // We own the channel now — clear any stale FAILED marker a previous deaf
    // session left, so the marker reflects the current holder (FR #2444).
    bound = true; // shutdown() may now unlink this socket — it's ours
    clearFailureMarker();
    // Restore umask for any subsequent file ops the runtime might do.
    process.umask(previousUmask);
    // Defense-in-depth: belt-and-suspenders chmod even though umask
    // should have done the right thing at bind time. On some kernels
    // umask doesn't apply to AF_UNIX socket creation.
    try {
      fs.chmodSync(SOCKET_PATH, 0o600);
    } catch (e) {
      console.error(`[${SERVER_NAME}] could not chmod socket: ${e.message}`);
    }
    console.error(
      `[${SERVER_NAME}] listening on unix:${SOCKET_PATH} ` +
        `(umask 0077 at bind; chmod 0600 defense-in-depth)`,
    );
    if (SHARED_TOKEN) {
      console.error(`[${SERVER_NAME}] bearer-token gating active (defense in depth)`);
    }
    startBackgroundUpdate();
  });
} else if (CHANNEL_REFUSED) {
  writeFailureMarker(CHANNEL_REFUSED);
  console.error(`[${SERVER_NAME}] ${CHANNEL_REFUSED}`);
  startBackgroundUpdate();
} else {
  server.on('error', (err) => {
    if (err && err.code === 'EADDRINUSE') {
      refuseDeaf(unbindableReason(`http://${SERVER_HOST}:${SERVER_PORT}`));
    }
    // Any other bind error would otherwise die on the bare throw below with no
    // marker, leaving the seat silently deaf to live-wake. Capture err.code +
    // err.message so the real cause is diagnosable (FR #2444), mirroring the unix
    // fall-through. markerPath() resolves to the http-<port>.FAILED sibling.
    writeFailureMarker(
      `failed to bind http://${SERVER_HOST}:${SERVER_PORT} (${err && err.code ? err.code : 'unknown'}: ` +
        `${err && err.message ? err.message : err}) — THIS Claude Code session is deaf to live-wake`,
    );
    throw err;
  });
  server.listen(SERVER_PORT, SERVER_HOST, () => {
    clearFailureMarker();
    console.error(`[${SERVER_NAME}] listening on http://${SERVER_HOST}:${SERVER_PORT}`);
    console.error(`[${SERVER_NAME}] bearer-token gating active`);
    startBackgroundUpdate();
  });
}

for (const sig of ['SIGTERM', 'SIGINT', 'SIGHUP']) {
  process.on(sig, () => shutdown(0, { flush: true }));
}

// Parent-death without a signal: when Claude Code closes the stdio pipe on
// session teardown, this child's stdin reaches EOF. The MCP SDK keeps stdin
// flowing (it has a 'data' listener) but does NOT surface EOF via onclose, so
// listen for 'end' directly — a separate event from 'data', so no conflict with
// the SDK's reader, and no resume() needed (the SDK already put stdin in flowing
// mode). Without this an orphaned server lingers holding the socket, and the
// launcher's liveness probe then gets a live response and aborts.
process.stdin.on('end', () => shutdown(0));
// Defense-in-depth: if the MCP layer itself closes the transport, clean up too.
mcp.onclose = () => shutdown(0);
