<?php

namespace Tests\Unit\Support;

use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\SecretScrubber;
use App\Bridge\Support\UntrustedText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The app's one credential redactor (card#8433).
 *
 * ⭐ EVERY CASE ASSERTS BOTH DIRECTIONS — the planted value is GONE and something the
 * caller can still read is THERE. An absence-only assertion is satisfied by a redactor
 * that dropped the whole string, which would silently turn every message this thing
 * protects into an empty one, and no test would notice.
 *
 * The shape cases came over from `RefusalContextTest` with the method. The POSITIONAL cases
 * are new, and each one names which entry point reaches it: `text()` covers an embedded
 * `http(s)://…` run, `url()` covers the whole value including a SCHEMELESS one, and
 * `test_only_url_reaches_a_value_carrying_no_scheme` is the discriminator that keeps the two
 * from being collapsed into one.
 */
class SecretScrubberTest extends TestCase
{
    /**
     * @return list<array{0: string}>
     */
    public static function credentialBodies(): array
    {
        return [
            'json token value' => ['{"token":"ghp_SUPERSECRETVALUE1234567890"}'],
            'json api_token key (key-contains)' => ['{"api_token":"ghp_SUPERSECRETVALUE1234567890"}'],
            'json access_token key' => ['{"access_token":"ghp_SUPERSECRETVALUE1234567890"}'],
            'json password value' => ['{"password":"SUPERSECRETVALUE1234567890"}'],
            'json authorization value' => ['{"authorization":"Bearer SUPERSECRETVALUE1234567890"}'],
            'bearer scheme in prose' => ['upstream sent header Bearer SUPERSECRETVALUE1234567890 back'],
            'github token scheme' => ['Authorization: token SUPERSECRETVALUE1234567890'],
            'query/form style' => ['api_key=SUPERSECRETVALUE1234567890&board=8'],
        ];
    }

    #[DataProvider('credentialBodies')]
    public function test_text_redacts_credential_adjacent_values(string $body): void
    {
        $scrubbed = SecretScrubber::text($body);

        $this->assertStringNotContainsString('SUPERSECRETVALUE1234567890', $scrubbed);
        $this->assertStringContainsString('[REDACTED]', $scrubbed);
    }

    public function test_text_leaves_a_benign_body_intact(): void
    {
        $body = '{"error":"invalid stage","card_id":5,"board_id":8}';

        $this->assertSame($body, SecretScrubber::text($body));
    }

    public function test_text_redacts_even_a_short_bearer_value(): void
    {
        // Bearer/Basic take NO length floor — a short-but-real echoed token must not slip.
        $scrubbed = SecretScrubber::text('echoed header: Authorization: Bearer wb-tok8');

        $this->assertStringNotContainsString('wb-tok8', $scrubbed);
        $this->assertStringContainsString('[REDACTED]', $scrubbed);
    }

    public function test_text_redacts_a_github_token_prefix_anywhere(): void
    {
        // Unambiguous prefixes are redacted even un-keyed / in an odd body shape.
        $scrubbed = SecretScrubber::text('{"note":"leaked ghp_abcDEF123456 in a nested field"}');

        $this->assertStringNotContainsString('ghp_abcDEF123456', $scrubbed);
        $this->assertStringContainsString('[REDACTED]', $scrubbed);
    }

    public function test_text_redacts_a_mezzanine_token_whatever_its_characters(): void
    {
        // The alphabet is not pinned, so the canary carries characters a [A-Za-z0-9] class
        // would stop at — a partial redaction would leave the tail readable.
        $scrubbed = SecretScrubber::text('refused: mzr_a.b~c/d-e_9 was revoked');   // gitleaks:allow — test fixture

        $this->assertStringNotContainsString('a.b~c', $scrubbed);
        $this->assertStringNotContainsString('d-e_9', $scrubbed);
        $this->assertSame('refused: [REDACTED] was revoked', $scrubbed);
    }

    public function test_text_preserves_prose_after_the_word_token(): void
    {
        // The `token` scheme's length floor keeps ordinary error prose readable.
        $body = '{"message":"your token expired; the token cannot write custom fields"}';

        $this->assertSame($body, SecretScrubber::text($body));
    }

    public function test_url_strips_userinfo_and_keeps_the_endpoint_readable(): void
    {
        $safe = SecretScrubber::url('https://svc:SUPERSECRETVALUE1234567890@board.example/api/v3');

        $this->assertStringNotContainsString('SUPERSECRETVALUE1234567890', $safe);
        $this->assertSame('https://***@board.example/api/v3', $safe);
    }

    public function test_url_strips_the_query_even_under_a_benign_parameter_name(): void
    {
        // ⭐ THE CASE THE SHAPE RULES CANNOT REACH. `k` matches no sensitive-key pattern,
        // so only the POSITIONAL rule removes this.
        $safe = SecretScrubber::url('https://board.example/api/v3?k=SUPERSECRETVALUE1234567890');

        $this->assertStringNotContainsString('SUPERSECRETVALUE1234567890', $safe);
        $this->assertSame('https://board.example/api/v3?[REDACTED]', $safe);
    }

    public function test_text_applies_the_positional_rule_to_an_embedded_url(): void
    {
        // What a third-party handler's own message looks like: a URL it composed, inside
        // prose we did not. Neither `k` nor the userinfo password matches a shape rule.
        $this->assertSame(
            'push to https://ops.example/hook?[REDACTED] failed',
            SecretScrubber::text('push to https://ops.example/hook?k=SUPERSECRETVALUE1234567890 failed'),
        );
        $this->assertSame(
            'GET https://***@board.example/api/v3 refused',
            SecretScrubber::text('GET https://svc:SUPERSECRETVALUE1234567890@board.example/api/v3 refused'),
        );
    }

    public function test_only_url_reaches_a_value_carrying_no_scheme(): void
    {
        // ⭐ WHY url() IS NOT A WRAPPER text() COULD ABSORB. text()'s embedded-URL pass
        // anchors on `http(s)://`; `UrlValidator` quotes a SCHEMELESS value on the very
        // branch that refuses it for having no usable scheme, and only url() covers that.
        $raw = 'svc:SUPERSECRETVALUE1234567890@board.example/api';

        $this->assertStringContainsString('SUPERSECRETVALUE1234567890', SecretScrubber::text($raw));
        $this->assertSame('***@board.example/api', SecretScrubber::url($raw));
    }

    public function test_url_strips_a_fragment(): void
    {
        $this->assertSame(
            'https://board.example/api#[REDACTED]',
            SecretScrubber::url('https://board.example/api#SUPERSECRETVALUE1234567890'),
        );
    }

    public function test_url_redacts_a_value_that_does_not_parse_as_a_url(): void
    {
        // ⭐ WHY THE RULE IS LEXICAL. `UrlValidator::httpUrl()` quotes the value on its
        // `is not a valid URL` branch — the branch reached BECAUSE parse_url() failed — so
        // a parse_url()-based redactor would give up exactly where it is needed and echo
        // the credential. A non-numeric port is one such value.
        $raw = 'https://svc:SUPERSECRETVALUE1234567890@board.example:notaport/api';
        $this->assertFalse(parse_url($raw));

        $safe = SecretScrubber::url($raw);

        $this->assertStringNotContainsString('SUPERSECRETVALUE1234567890', $safe);
        $this->assertSame('https://***@board.example:notaport/api', $safe);
    }

    public function test_url_leaves_an_ordinary_endpoint_untouched(): void
    {
        // The verdicts these messages carry are ABOUT the scheme/host/path, so redacting
        // those would make the message name a value the operator cannot find in their config.
        foreach (['https://board.example/api/v3', 'http://127.0.0.1:8000/api/v3', 'not-a-url', 'not a url'] as $value) {
            $this->assertSame($value, SecretScrubber::url($value));
        }
    }

    /**
     * ⭐ THE USERINFO IS BOUND AT THE LAST `@`, NOT AT THE FIRST `/`, `?` OR `#`.
     *
     * `/` is in the base64 alphabet and `?`/`#` are ordinary generated-password characters,
     * so all three occur in a real userinfo. A userinfo bounded by `[^/?#]*` cannot reach
     * the `@` behind them and left the credential in the message.
     *
     * ⛔ THE `?` AND `#` SHAPES ARE WHY THIS IS ASSERTED ON THE EXACT STRING rather than on
     * `[REDACTED]` being present: under the old bound the query cut still fired, so the
     * output CARRIED `[REDACTED]` while the password's head sat in front of it. A
     * presence-of-`[REDACTED]` assertion — and an operator reading the line — called that
     * safe. Absence of the canary plus the exact survivor is the only pair that catches it.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function userinfoDelimiters(): array
    {
        return [
            // [what an operator's generated password can contain, the whole scrubbed value]
            'slash in the password (base64 alphabet)' => [
                'http://svc:CANARYab/cdSYNTH@kanban.internal/api/v3',
                'http://***@kanban.internal/api/v3',
            ],
            'question mark in the password' => [
                'http://svc:CANARYsec?retSYNTH@kanban.internal/api/v3',
                'http://***@kanban.internal/api/v3',
            ],
            'hash in the password' => [
                'http://svc:CANARYsec#fragSYNTH@kanban.internal/api/v3',
                'http://***@kanban.internal/api/v3',
            ],
        ];
    }

    #[DataProvider('userinfoDelimiters')]
    public function test_url_strips_a_userinfo_containing_a_url_delimiter(string $raw, string $expected): void
    {
        $safe = SecretScrubber::url($raw);

        $this->assertStringNotContainsString('CANARY', $safe);
        $this->assertSame($expected, $safe);
    }

    #[DataProvider('userinfoDelimiters')]
    public function test_text_strips_a_userinfo_containing_a_url_delimiter(string $raw, string $expected): void
    {
        // The same hole was in the embedded-URL pass, so it was never confined to the
        // config-value leg: a handler's own message quoting the URL it called leaked too.
        $safe = SecretScrubber::text('GET '.$raw.' failed');

        $this->assertStringNotContainsString('CANARY', $safe);
        $this->assertSame('GET '.$expected.' failed', $safe);
    }

    public function test_the_userinfo_binding_keeps_everything_after_the_last_at_sign(): void
    {
        // ⭐ THE REGRESSION CASE FOR THE LAST-`@` BINDING. `UrlValidator` quotes a
        // whitespace-bearing value on the branch that exists to say "check for paste
        // errors"; a binding that ran past the last `@` would swallow the rest of the message.
        //
        // ⛔ THIS USED TO BE NAMED `…still_stops_at_whitespace`, AND THAT RULE WAS THE LEAK
        // card#9528 (a) RECORDS — re-derived rather than deleted. Stopping at whitespace
        // cannot reach an `@` BEHIND a space, and a space is precisely what a paste error puts
        // in a userinfo, so the whole password came back on that same branch. What survives of
        // the old case is this: the text after the binding must still be there.
        $this->assertSame(
            'https://***@remote host:8787',
            SecretScrubber::url('https://svc:CANARYSYNTHETIC@remote host:8787'),
        );
    }

    /**
     * ⭐ SHAPE (a) OF card#9528 — A USERINFO CONTAINING WHITESPACE.
     *
     * The old binding stopped at the first whitespace, so it could not reach the `@` behind a
     * space and `UrlValidator::httpUrl()`'s *contains whitespace; check for paste errors*
     * branch — the one branch a pasted-with-a-space credential always lands on — quoted the
     * password in full to `bridge:check`, `bridge:provision` and every log they reach.
     */
    public function test_url_strips_a_userinfo_containing_whitespace(): void
    {
        $safe = SecretScrubber::url('https://svc:CANARYSYNTHETIC TAIL@bridge.example.com/webhooks');

        $this->assertStringNotContainsString('CANARYSYNTHETIC', $safe);
        $this->assertSame('https://***@bridge.example.com/webhooks', $safe);
    }

    public function test_an_at_sign_outside_the_userinfo_over_redacts_and_that_is_the_accepted_cost(): void
    {
        // ⚠ PINNING THE COST, NOT A DESIRED BEHAVIOUR. Binding at the last `@` means an `@`
        // in a PATH or QUERY is taken for a userinfo terminator and the host/path in front
        // of it goes. That is the side this class declares it errs on — the alternative
        // bound echoed real credentials — and it is stated on the class docblock. If a
        // future change narrows the binding, this case must be re-derived, not deleted.
        $this->assertSame('https://***@user/x', SecretScrubber::url('https://h/@user/x'));
        $this->assertSame(
            'GET https://***@b.example failed',
            SecretScrubber::text('GET https://board.example/api?to=a@b.example failed'),
        );
        // The cost card#9528 (a) ADDED to this one: with the binding no longer stopping at
        // whitespace, an `@` sitting in the prose AFTER the value takes the whole value with
        // it. Same side of the trade — an unredacted password was what the old bound bought.
        $this->assertSame('https://***@x:8787', SecretScrubber::url('https://svc:CANARYSYNTHETIC@remote host@x:8787'));
    }

    public function test_text_reaches_a_url_whose_slashes_are_json_escaped(): void
    {
        // ⭐ THE ONLY INPUT `RefusalContext::from()` EVER HAS IS A KANBAN JSON BODY, and
        // Symfony's `JsonResponse::DEFAULT_ENCODING_OPTIONS` does not set
        // `JSON_UNESCAPED_SLASHES` — so the wire form is `https:\/\/…`. A pass keyed on
        // `://` alone was inert on precisely the surface it was written for.
        //
        // ⛔ THE INPUT IS BUILT BY `json_encode`, NOT HAND-TYPED. Hand-typing the escaped
        // form is how the encoder's actual behaviour stopped being the thing under test.
        $body = json_encode(['error' => 'GET https://board.example/api/v3?k=CANARYSYNTHETIC failed']);
        $this->assertIsString($body);
        $this->assertStringContainsString('https:\/\/', $body);

        $scrubbed = SecretScrubber::text($body);

        $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed);
        $this->assertSame('{"error":"GET https:\\/\\/board.example\\/api\\/v3?[REDACTED] failed"}', $scrubbed);
    }

    public function test_text_reaches_a_json_escaped_urls_userinfo(): void
    {
        $body = json_encode(['error' => 'GET https://svc:CANARYSYNTHETIC@board.example/api/v3 failed']);
        $this->assertIsString($body);

        $scrubbed = SecretScrubber::text($body);

        $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed);
        $this->assertSame('{"error":"GET https:\\/\\/***@board.example\\/api\\/v3 failed"}', $scrubbed);
    }

    public function test_the_redaction_run_ends_at_whitespace_and_takes_what_it_covers(): void
    {
        // ⚠ A STATED BOUND UNDER TEST, NOT A PROPERTY WORTH KEEPING. Everything from the
        // `?`/`#` to the next whitespace goes: a comma-joined second URL and a closing
        // bracket included. It is not narrowed because every earlier stop (`,`, `)`,
        // trailing punctuation) also occurs INSIDE real query strings, where stopping there
        // leaves the tail of the credential in the message — a leak traded for cosmetics.
        // If the run is ever narrowed, the class docblock and DL-344 must move with it.
        $this->assertSame(
            'urls: https://a.example/?[REDACTED]',
            SecretScrubber::text('urls: https://a.example/?k=1,https://b.example/?j=2'),
        );
        $this->assertSame(
            'see (https://x/?[REDACTED] for detail',
            SecretScrubber::text('see (https://x/?k=1) for detail'),
        );
    }

    /**
     * ⭐ SHAPE (b) OF card#9528 AT THE `text()` LEG, IN THE FORM IT ARRIVES IN.
     *
     * A raw `"` is illegal unencoded in a userinfo, and `json_encode` writes it as `\"`. The
     * embedded-URL run admitted `\/` and nothing else, so it STOPPED AT THAT BACKSLASH — before
     * the `@` — and the positional rule was handed a run with no userinfo in it at all. In a
     * JSON string EVERY backslash begins an escape; ending the run at one is what ended it early.
     *
     * ⛔ THE INPUT IS BUILT BY `json_encode`, NOT HAND-TYPED, for the reason
     * `test_text_reaches_a_url_whose_slashes_are_json_escaped` states.
     */
    public function test_text_reaches_a_json_escaped_urls_userinfo_through_an_escaped_quote(): void
    {
        $body = json_encode(['error' => 'GET https://svc:CANARYSYNTHETIC"tail@board.example/api/v3 failed']);
        $this->assertIsString($body);
        $this->assertStringContainsString('\\"', $body, 'the encoder did not escape the quote, so this input is not the wire form');

        $scrubbed = SecretScrubber::text($body);

        $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed);
        $this->assertSame('{"error":"GET https:\\/\\/***@board.example\\/api\\/v3 failed"}', $scrubbed);
    }

    /**
     * ⭐ THE SAME ESCAPED-QUOTE TERMINATOR AT THE OTHER TWO VALUE RUNS (card#9528 R2 review).
     *
     * The class STATED the rule — in a JSON string every backslash begins an escape — and then
     * carried TWO spellings of it. The embedded-URL and auth-scheme runs applied it; the
     * HEADER-form run (`[^\r\n"]+`) and the `key=value` value run (`[^&\s"]+`) did not, so both
     * ended at the `\` of an escaped `\"` INSIDE the credential and printed `[REDACTED]`
     * followed by the rest of the secret — the DANGEROUS form this card is named for, because
     * an operator, a reviewer and any presence-of-`[REDACTED]` assertion all read it as a
     * redaction. All four runs now come from ONE helper on {@see SecretScrubber}, so there is
     * no third spelling of the bound to forget.
     *
     * ⛔ THE CANARY SITS ON BOTH SIDES OF THE ESCAPE, and that is what makes the absence
     * assertion able to fail at all: the HEAD was already redacted before this change and only
     * the TAIL leaked, so a canary planted only in front of the quote passes on the broken code.
     *
     * ⛔ ONE CASE PER PHPUNIT TEST, NOT A LOOP INSIDE ONE. Both runs carry the same defect, and
     * a loop stops at the first failing case — which would have left the second run's leak
     * unwitnessed behind the first one's red.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function valueRunsEndingAtAnEscapedQuote(): array
    {
        return [
            // [the credential-bearing text, the whole scrubbed result of the json_encode()d body]
            'header form' => ['authorization: CANARYSYNTHETIC"CANARYSYNTHETICTAIL', '{"e":"authorization: [REDACTED]"}'],
            'key=value form' => ['token=CANARYSYNTHETIC"CANARYSYNTHETICTAIL', '{"e":"token=[REDACTED]"}'],
        ];
    }

    /**
     * ⛔ THE INPUT IS BUILT BY `json_encode`, NOT HAND-TYPED, for the reason
     * `test_text_reaches_a_url_whose_slashes_are_json_escaped` states.
     */
    #[DataProvider('valueRunsEndingAtAnEscapedQuote')]
    public function test_text_redacts_a_value_run_that_ends_at_a_json_escaped_quote(string $value, string $expected): void
    {
        $body = json_encode(['e' => $value]);
        $this->assertIsString($body);
        $this->assertStringContainsString('\\"', $body, 'the encoder did not escape the quote, so this input is not the wire form');

        $scrubbed = SecretScrubber::text($body);

        $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed);
        $this->assertSame($expected, $scrubbed);
    }

    /**
     * Asserted on the whole result: a redaction that leaves the tail of the value standing still
     * prints `[REDACTED]`.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function quotedValues(): array
    {
        return [
            'key=value' => ['refused password="CANARY" for svc', 'refused password=[REDACTED] for svc'],
            'key=value with a space in the value' => ['password="CANARY one CANARY" for svc', 'password=[REDACTED] for svc'],
            'key=value with an ampersand in the value' => ['password="CANARY&CANARY"&board=8', 'password=[REDACTED]&board=8'],
            'key=value with an escaped quote in the value' => ['password="CANARY\\"CANARY" for svc', 'password=[REDACTED] for svc'],
            'key=value opening with JSON punctuation' => ['password="},CANARY" for svc', 'password=[REDACTED] for svc'],
            'key=value with no closing quote' => ["password=\"CANARY one CANARY\nnext line", "password=[REDACTED]\nnext line"],
            'header name' => ['X-Api-Key: "CANARY" refused', 'X-Api-Key: [REDACTED] refused'],
            'header name with a scheme before the quote' => ['Authorization: Bearer "CANARY" refused', 'Authorization: [REDACTED] refused'],
            'header name with a scheme and a no-break space' => ["Authorization: Bearer\u{00A0}\"CANARY\" refused", 'Authorization: [REDACTED] refused'],
            'bearer' => ['sent Bearer "CANARY" upstream', 'sent Bearer [REDACTED] upstream'],
            'basic' => ['sent Basic "svc:CANARY CANARY" upstream', 'sent Basic [REDACTED] upstream'],
        ];
    }

    #[DataProvider('quotedValues')]
    public function test_text_redacts_a_quoted_value(string $text, string $expected): void
    {
        $this->assertSame($expected, SecretScrubber::text($text));
    }

    #[DataProvider('quotedValues')]
    public function test_text_redacts_a_quoted_value_inside_a_json_body(string $text, string $expected): void
    {
        $body = json_encode(['error' => $text, 'card_id' => 5]);
        $this->assertIsString($body);

        $scrubbed = SecretScrubber::text($body);

        $this->assertStringNotContainsString('CANARY', $scrubbed);
        $decoded = json_decode($scrubbed, true);
        $this->assertIsArray($decoded, 'the redaction took a quote that delimits the JSON');
        $this->assertSame(5, $decoded['card_id']);
        $this->assertStringContainsString('[REDACTED]', $decoded['error']);
    }

    public function test_a_quoted_value_inside_a_json_body_ends_at_its_closing_quote(): void
    {
        $this->assertSame(
            '{"error":"password=[REDACTED] for svc"}',
            SecretScrubber::text('{"error":"password=\\"CANARY one CANARY\\" for svc"}'),
        );
    }

    /** @return array<string, array{0: string}> */
    public static function credentialsAfterAQuotedName(): array
    {
        return [
            'bearer after a quoted bearer' => ['{"error":"expected \\"Bearer \\" prefix, got \\"Bearer CANARY1\\""}'],
            'basic after a quoted bearer' => ['{"error":"header must start with \\"Bearer \\", got \\"Basic CANARY1\\""}'],
            'bearer after a quoted key' => ['{"error":"use \\"token=\\" in the query, not \\"Bearer CANARY1\\""}'],
            'github token scheme after a quoted bearer' => ['{"error":"not \\"Bearer \\" but \\"token CANARY0123456789\\""}'],
            'a scheme split from its value by a newline' => ["use token=\" and Bearer\nCANARY1"],
        ];
    }

    /** A quoted name opens no value, and must not hide the scheme word of the credential after it. */
    #[DataProvider('credentialsAfterAQuotedName')]
    public function test_text_redacts_a_credential_that_follows_a_quoted_name(string $text): void
    {
        $this->assertStringNotContainsString('CANARY', SecretScrubber::text($text));
    }

    /** The quote after the key or scheme closes the JSON string here, so there is no value to redact. */
    public function test_a_quote_that_closes_a_json_string_is_not_taken_for_an_opening_one(): void
    {
        foreach ([
            '{"error":"missing token:","card_id":5}',
            '{"error":"missing token=", "card_id":5}',
            '{"errors":[{"error":"expected Bearer "},{"error":"invalid stage"}]}',
            '{"error":"missing token="}',
            "{\n  \"error\": \"missing token:\",\n  \"card_id\": 5\n}",
            'password="" was refused',
        ] as $body) {
            $this->assertSame($body, SecretScrubber::text($body));
        }
    }

    /** The accepted cost of the quoted value: in prose, a closing quote reads as an opening one. */
    public function test_a_closing_quote_in_prose_takes_the_rest_of_the_line(): void
    {
        $this->assertSame(
            "must start with \"Bearer [REDACTED]\nnext line",
            SecretScrubber::text("must start with \"Bearer \" prefix\nnext line"),
        );
    }

    /**
     * ⛔ A STATED BOUND THAT WAS BEING RELIED ON UNSTATED (card#9528 R2 review): `<` AND `>`
     * END THE EMBEDDED-URL RUN.
     *
     * They delimit a URL in prose and in HTML/markdown, so the run ends BEFORE the `@` and the
     * positional rule is handed a run with no userinfo in it — the line comes back VERBATIM,
     * canary and all. An unstated bound reads as a guarantee, which is the entire reason this
     * class states its bounds; the exposure is foreign text only, because a value of ours
     * carrying either character is refused at the config door.
     *
     * ⚠ THIS PINS THE BOUND, NOT THE FIX — green before this change and after it. It is also
     * the control on the consolidation onto one value-run helper: drop `<>` from this site's
     * extra terminators and this case reds.
     */
    public function test_the_embedded_url_run_ends_at_an_angle_bracket_and_that_is_a_stated_bound(): void
    {
        foreach (['<', '>'] as $delimiter) {
            $raw = 'GET https://svc:CANARYSYNTHETIC'.$delimiter.'tail@board.example/api/v3 failed';

            $this->assertSame($raw, SecretScrubber::text($raw), $delimiter.' no longer ends the embedded-URL run, so the stated bound is wrong');
        }
    }

    /**
     * The same early terminator on a character RFC 3986 ALLOWS UNENCODED in a userinfo, so
     * `UrlValidator::httpUrl()` accepts such a base and a generated password can legitimately
     * carry one: `'` is a sub-delim. The run excluded it, so it ended before the `@`.
     *
     * ⚠ On `bridge:provision` this one was masked by a caller-side substitution
     * (`ProvisionCommand::apiErrorText()` replaces the receiver URL it holds), never closed —
     * the bare scrub leaked it, which is what this pins.
     */
    public function test_text_reaches_a_userinfo_containing_an_apostrophe(): void
    {
        $safe = SecretScrubber::text("GET https://svc:CANARYSYNTHETIC'tail@board.example/api/v3 refused");

        $this->assertStringNotContainsString('CANARYSYNTHETIC', $safe);
        $this->assertSame('GET https://***@board.example/api/v3 refused', $safe);
    }

    /**
     * ⭐ THE CLASS card#9528 comment 5425 NAMES: A VALUE RUN THAT ENDS BEFORE THE VALUE DOES.
     * The auth-scheme and `key=value` rules each bound their value with a character set, and a
     * character outside it ended the run with the rest of the secret written out verbatim —
     * `[REDACTED]` present in the output, so an operator, a reviewer and any
     * presence-of-`[REDACTED]` assertion all read the leak as a redaction.
     *
     * Each case is asserted on the WHOLE result for that reason, never on absence alone.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function valueRunsThatEndedEarly(): array
    {
        return [
            // [the text, the whole scrubbed result]
            // `id|secret` is Sanctum's format — the shape of kanban's own API tokens.
            'bearer carrying a sanctum id|secret' => ['Bearer 12|CANARYSYNTHETIC', 'Bearer [REDACTED]'],
            // The form a kanban 4xx body arrives in: JSON escapes every forward slash.
            'bearer carrying a JSON-escaped slash' => ['Bearer abc\\/CANARYSYNTHETIC', 'Bearer [REDACTED]'],
            'basic carrying a pipe' => ['Basic dXNlcjpwYXNz|CANARYSYNTHETIC', 'Basic [REDACTED]'],
            'github token scheme carrying a pipe' => ['token 0123456789abcdef|CANARYSYNTHETIC', 'token [REDACTED]'],
            'github token scheme carrying a JSON-escaped slash' => ['token 0123456789abcdef\\/CANARYSYNTHETIC', 'token [REDACTED]'],
            // The `key=value` rule needed a word boundary before `token`, which `_` blocks, and
            // `api_token` is not one of the spellings SENSITIVE enumerates.
            'key joining the sensitive word with an underscore' => ['api_token=CANARYSYNTHETIC', 'api_token=[REDACTED]'],
            'key joining the sensitive word with a dot' => ['auth.token=CANARYSYNTHETIC', 'auth.token=[REDACTED]'],
            'key prefixed before an enumerated spelling' => ['x_api_key=CANARYSYNTHETIC', 'x_api_key=[REDACTED]'],
            // ⭐ R1 REVIEW OF THIS CARD: the first cut replaced the value CHARACTER LIST with a
            // WIDER character list, so the run still ended at the first character the list
            // happened to forget — `:` `%` `!` `'` `,` `;` `(` were all outside it. Each row
            // below came back as `[REDACTED]` followed by the rest of the secret. The run is
            // now bound by EXCLUSION, to the next character that cannot be inside an HTTP
            // header value at all, so no row here is a spelling this list has to enumerate.
            'basic carrying a colon — the form Basic credentials are written in' => ['Basic user:CANARYSYNTHETIC', 'Basic [REDACTED]'],
            'bearer carrying a percent-escape' => ['Bearer C%2FtailCANARYSYNTHETIC', 'Bearer [REDACTED]'],
            'bearer carrying an apostrophe — a sub-delim legal unencoded in a userinfo' => ["Bearer C'CANARYSYNTHETIC", 'Bearer [REDACTED]'],
            'bearer carrying an exclamation mark' => ['Bearer C!CANARYSYNTHETIC', 'Bearer [REDACTED]'],
            'bearer carrying a comma' => ['Bearer a,CANARYSYNTHETIC', 'Bearer [REDACTED]'],
            'bearer carrying a semicolon' => ['Bearer a;CANARYSYNTHETIC', 'Bearer [REDACTED]'],
            'bearer carrying a parenthesis' => ['Bearer a(CANARYSYNTHETIC', 'Bearer [REDACTED]'],
            // The KEY was an enumeration too, and the bracketed nested form is the ordinary
            // PHP/Rails/Laravel query spelling — raw, and percent-encoded as a browser sends it.
            'key in the bracketed nested form' => ['params[api_token]=CANARYSYNTHETIC', 'params[api_token]=[REDACTED]'],
            'key in the percent-encoded bracketed form' => ['user%5Btoken%5D=CANARYSYNTHETIC', 'user%5Btoken%5D=[REDACTED]'],
        ];
    }

    #[DataProvider('valueRunsThatEndedEarly')]
    public function test_text_redacts_a_whole_value_whose_run_used_to_end_early(string $text, string $expected): void
    {
        $scrubbed = SecretScrubber::text($text);

        $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed);
        $this->assertSame($expected, $scrubbed);
    }

    /**
     * ⭐ THE POPULATION IS THE DEFECT CLASS, DERIVED FROM THE OPERATOR SURFACE ITSELF — not
     * from a Unicode table (card#9528 comment 5426, and its R1 review).
     *
     * The reported defect is *a separator the operator's terminal renders as an ordinary
     * space*: the token then prints with a space in front of it, which reads as though the
     * redactor had looked at it and passed it.
     *
     * ⛔ THE PREVIOUS CUT OF THIS TEST DERIVED ITS DENOMINATOR FROM `\p{Zs}` — the same table
     * the constant under test encoded — so it could only ever prove that two copies of one
     * list agreed, and U+2028, U+2029 and U+0085 leaked while sitting OUTSIDE ITS OWN
     * DENOMINATOR. A drift guard between two copies of a list is not a test of the defect.
     *
     * So membership is decided by `UntrustedText::forOperator()`'s OWN rendering: a codepoint
     * is in the class when the surface an operator reads turns it into a plain space. Nothing
     * here knows or cares which Unicode category that is, which is why a table that moves
     * cannot move this denominator out from under the assertion.
     *
     * ⛔ THREE GUARDS, AND THE THIRD IS A CONTROL RATHER THAN A COVERAGE CLAIM. The population
     * must be non-empty; it must contain BOTH the originally reported instance (U+00A0) and
     * the one the replaced denominator could not see (U+2028); and it must EXCLUDE an ordinary
     * letter — without that last one a classifier answering *yes* to everything would satisfy
     * the whole loop.
     */
    public function test_text_redacts_an_auth_scheme_separated_by_anything_the_operator_reads_as_a_space(): void
    {
        $separators = [];
        for ($codepoint = 0; $codepoint <= 0xFFFF; $codepoint++) {
            $char = mb_chr($codepoint, 'UTF-8');
            if (is_string($char) && UntrustedText::forOperator('A'.$char.'B') === 'A B') {
                $separators[$codepoint] = $char;
            }
        }
        $this->assertNotSame([], $separators, 'the derived separator population is empty, so the loop below asserts nothing');
        $this->assertArrayHasKey(0xA0, $separators, 'the reported instance is outside the derived population, so this test is not about it');
        $this->assertArrayHasKey(0x2028, $separators, 'U+2028 renders as a space and leaked the whole token past the \p{Zs} denominator this replaced');
        $this->assertArrayNotHasKey(0x78, $separators, 'the letter x classifies as a separator, so the classifier says yes to everything and the loop proves nothing');

        foreach ($separators as $codepoint => $separator) {
            foreach (['Bearer', 'Basic', 'token'] as $scheme) {
                $where = sprintf('%s separated by U+%04X', $scheme, $codepoint);
                $scrubbed = SecretScrubber::text($scheme.$separator.'CANARYSYNTHETICVALUE');

                $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed, $where);
                $this->assertSame($scheme.' [REDACTED]', $scrubbed, $where);
            }
        }
    }

    /**
     * The other half of the same class, and the reason the rule is not written in terms of
     * *whitespace* at all: a separator the operator surface ESCAPES rather than collapses
     * (`\x{200B}`) still sits between a scheme and its value, and the token behind it is no
     * less a credential. The separator is bound by EXCLUSION — anything that is not a visible
     * ASCII character — so these need no enumerating either, and the derived loop above is a
     * SUBSET of what the rule reaches rather than its edge.
     */
    public function test_text_redacts_an_auth_scheme_separated_by_a_character_the_operator_surface_shows(): void
    {
        foreach (["\u{200B}" => 'U+200B ZERO WIDTH SPACE', "\u{180E}" => 'U+180E MONGOLIAN VOWEL SEPARATOR', "\u{FEFF}" => 'U+FEFF BOM'] as $separator => $where) {
            $scrubbed = SecretScrubber::text('Bearer'.$separator.'CANARYSYNTHETICVALUE');

            $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed, $where);
            $this->assertSame('Bearer [REDACTED]', $scrubbed, $where);
        }
    }

    /**
     * ⭐ THE HEADER FORM, WHICH NO RULE MATCHED AT ALL (card#9528 R1 review).
     *
     * `authorization` and `x-api-key` are both in this class's OWN sensitive list, and an
     * echoed `Name: value` header still carried its value out verbatim: the `key=value` rule
     * needs an `=`, the JSON rule needs quotes, and an opaque `Authorization:` value is not a
     * `Bearer` scheme. An echoed request header is ordinary content of the upstream error
     * bodies this class exists to read.
     */
    public function test_text_redacts_a_credential_echoed_in_the_header_form(): void
    {
        foreach ([
            'authorization' => ['upstream echoed authorization: CANARYSYNTHETICVALUE', 'upstream echoed authorization: [REDACTED]'],
            'x-api-key' => ['X-Api-Key: CANARYSYNTHETICVALUE', 'X-Api-Key: [REDACTED]'],
            'authorization carrying a scheme' => ['Authorization: Bearer CANARYSYNTHETICVALUE', 'Authorization: [REDACTED]'],
            'api_token, the underscore-joined spelling' => ['api_token: CANARYSYNTHETICVALUE', 'api_token: [REDACTED]'],
            'client_secret' => ['client_secret: CANARYSYNTHETICVALUE', 'client_secret: [REDACTED]'],
        ] as $where => [$text, $expected]) {
            $scrubbed = SecretScrubber::text($text);

            $this->assertStringNotContainsString('CANARYSYNTHETIC', $scrubbed, $where);
            $this->assertSame($expected, $scrubbed, $where);
        }
    }

    /**
     * ⛔ THE COST CONTROL FOR THE RULE ABOVE, AND IT IS WHAT FIXES THAT RULE'S BOUND. These
     * lines carry a PATH, not a credential, and `bridge:check` prints exactly this shape — so
     * a colon rule keyed on the sensitive word appearing ANYWHERE in the key (which is the
     * right rule for `key=value`, where the far end names the field) would redact an
     * operator's own configuration out of the diagnostic that exists to show it to them.
     *
     * The discriminator is that a credential header ENDS with the sensitive word
     * (`api_token`, `x-api-key`, `client_secret`) while these compounds use it as a MODIFIER.
     * Without this test the rule above is satisfied by one that takes every line.
     */
    public function test_a_path_whose_key_merely_mentions_a_sensitive_word_is_left_readable(): void
    {
        $this->assertSame('secret_dir: /srv/bridge/.config', SecretScrubber::text('secret_dir: /srv/bridge/.config'));
        $this->assertSame('token_path: /srv/bridge/.config/kanban/token', SecretScrubber::text('token_path: /srv/bridge/.config/kanban/token'));
    }

    /**
     * ⛔ THE COST CONTROL FOR THE WIDER BINDING, and what says the run was BOUND rather than
     * merely widened again. The separator is now *anything that is not a visible ASCII
     * character*, so a rule reading one class too far would start eating ordinary prose — and
     * every line here is text an upstream error body genuinely carries. GREEN before this
     * change and after it.
     */
    public function test_the_scheme_binding_does_not_eat_prose(): void
    {
        $this->assertSame('Basically everything failed', SecretScrubber::text('Basically everything failed'));
        $this->assertSame('token expired', SecretScrubber::text('token expired'));
        $this->assertSame('the bearer. next', SecretScrubber::text('the bearer. next'));
        // ⚠ A STATED COST, NOT A PROPERTY: `Bearer` FOLLOWED BY A WORD IS REDACTED, exactly as
        // it was before this change. These keywords are not followed by prose in the bodies
        // this class reads, and a short-but-real token must not slip through on a length floor.
        $this->assertSame('Bearer [REDACTED] required', SecretScrubber::text('Bearer authentication required'));
    }

    /**
     * Every credential shape the shared vocabulary names, each with a body longer than any floor.
     * Keyed off `PastedSecretShape::VENDOR_TOKENS`, so a row added there with no sample fails here.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function vocabularyTokens(): array
    {
        $samples = PastedSecretShapeTest::vendorTokenRows();
        $tokens = ['aws-key-id' => [PastedSecretShapeTest::awsKeyId(), 'aws-key-id']];
        foreach (array_keys(PastedSecretShape::VENDOR_TOKENS) as $row) {
            foreach ($samples[$row][1] as $sample) {
                $tokens["{$row} {$sample}"] = [$sample.'CANARY0123456789', $row];
            }
        }

        return $tokens;
    }

    #[DataProvider('vocabularyTokens')]
    public function test_text_redacts_every_vocabulary_token_wherever_it_sits(string $token, string $row): void
    {
        foreach ([
            'alone' => '%s',
            'prose' => 'upstream refused %s for this host',
            'sentence end' => 'upstream refused %s.',
            'single quotes' => "bad value '%s' given",
            'parentheses' => 'bad value (%s), given',
            'a JSON value under a benign key' => '{"note":"%s","board_id":8}',
            'after a JSON-escaped newline' => '{"note":"refused:\n%s\nretry"}',
            'after a JSON unicode escape' => '{"note":"refused \u003C%s\u003E"}',
            'a URL path' => 'GET https://hooks.example/in/%s/send failed',
            'a JSON-escaped URL path' => '{"note":"https:\/\/hooks.example\/in\/%s\/send"}',
            'after a percent escape' => 'body was note%%3D%s&board=8',
        ] as $where => $template) {
            $expected = sprintf($template, '[REDACTED]');
            if ($where === 'sentence end' && $row === 'gh-installation-token') {
                // The row's stated cost, pinned on its own below.
                $expected = rtrim($expected, '.');
            }
            $this->assertSame($expected, SecretScrubber::text(sprintf($template, $token)), $where);
        }
    }

    public function test_text_redacts_a_whole_installation_token_in_the_jwt_format(): void
    {
        $scrubbed = SecretScrubber::text('refused '.PastedSecretShapeTest::installationToken().' here');

        $this->assertSame('refused [REDACTED] here', $scrubbed);
    }

    /** The `gh-installation-token` row's stated cost: its body admits `.` and `-`. */
    public function test_a_dot_or_hyphen_straight_after_an_installation_token_is_redacted_with_it(): void
    {
        $token = PastedSecretShapeTest::legacyInstallationToken();

        $this->assertSame('refused [REDACTED] Retry', SecretScrubber::text("refused {$token}. Retry"));
        $this->assertSame('refused [REDACTED] retry', SecretScrubber::text("refused {$token}- retry"));
    }

    public function test_a_classic_token_still_ends_at_a_dot_or_hyphen(): void
    {
        $token = 'ghp'.'_CANARY0123456789abcd';

        $this->assertSame('refused [REDACTED]. Retry', SecretScrubber::text("refused {$token}. Retry"));
        $this->assertSame('refused [REDACTED]- retry', SecretScrubber::text("refused {$token}- retry"));
    }

    /** A token cut short by whoever composed the text is still most of a credential. */
    public function test_text_redacts_a_vendor_prefix_with_a_short_body(): void
    {
        foreach (['ghp'.'_a', 'ghs'.'_a', 'github'.'_pat_a', 'glpat'.'-a', 'xoxb'.'-a', 'mzr'.'_a'] as $fragment) {
            $this->assertSame('cut at [REDACTED]', SecretScrubber::text('cut at '.$fragment));
            $this->assertSame('{"note":"cut\n[REDACTED]"}', SecretScrubber::text('{"note":"cut\n'.$fragment.'"}'));
        }
    }

    public function test_text_redacts_both_copies_of_a_token_pasted_twice(): void
    {
        $token = 'ghp'.'_CANARY0123456789abcd';

        $this->assertSame('refused [REDACTED][REDACTED] here', SecretScrubber::text("refused {$token}{$token} here"));
    }

    public function test_text_redacts_a_mezzanine_token_glued_to_what_precedes_it(): void
    {
        $token = 'mzr'.'_a.b~c/d-e_9CANARY01';

        $this->assertSame('{"note":"refused:\n[REDACTED]"}', SecretScrubber::text('{"note":"refused:\n'.$token.'"}'));
        $this->assertSame('note%3D[REDACTED] sent', SecretScrubber::text('note%3D'.$token.' sent'));
    }

    public function test_text_redacts_a_whole_mezzanine_token_joined_to_another_token(): void
    {
        $joined = 'glpat'.'-CANARY0123456789-'.'mzr'.'_a.b~c/CANARY';

        $this->assertStringNotContainsString('CANARY', SecretScrubber::text("refused {$joined} here"));
    }

    /** @return array<string, array{0: string}> */
    public static function ordinaryText(): array
    {
        return [
            'words ending in sk-' => ['task-promotion-reconcile-sweep, risk-assessment-for-release and disk-usage-threshold-check ran'],
            'a capitalised and a glued word' => ['Task-promotion-reconcile-sweep and DESK-sk-short'],
            'a branch name' => ['head fix/13439-task-promotion-reconcile-sweep is behind'],
            'a worktree path' => ['/srv/worktrees/awb-13439-disk-usage-threshold-check/app is missing'],
            'a Windows path' => ['C:\\new\\task-promotion-reconcile-sweep\\risk-assessment-for-release'],
            'a word ending in sk- after a JSON escape' => ['{"note":"ran:\ntask-promotion-reconcile-sweep\u003Crisk-assessment-for-release"}'],
            'a short sk- name' => ['sk-learn and sk-ssh-ed25519@openssh.com'],
            'a commit SHA' => ['head 8300e4870123456789abcdef0123456789abcdef is not on dev'],
            'an upper-case SHA' => ['8300E4870123456789ABCDEF0123456789ABCDEF'],
            'a delivery UUID' => ['delivery 0d9f6c1e-5a52-4f0e-9a52-1f3c5d7e9b11 was replayed'],
            'a URL' => ['GET https://api.github.example/repos/acme/task-board/pulls/1110/files returned 404'],
            'environment variable names' => ['set GITHUB_PAT_FOR_BOARD_WRITEBACK or GHS_TOKEN'],
            'bare prefixes' => ['a ghp_, glpat- or xoxb- prefix, or AKIA, is expected'],
            'a class name' => ['App\\Bridge\\Support\\SecretScrubber::text() threw'],
            'names holding ghs_ inside a word' => ['highs_total and laughs_bot were skipped'],
        ];
    }

    #[DataProvider('ordinaryText')]
    public function test_the_vocabulary_leaves_ordinary_text_alone(string $text): void
    {
        $this->assertSame($text, SecretScrubber::text($text));
    }

    /** The accepted cost of the `sk-` row: a long hyphenated name that starts with it reads as a key. */
    public function test_a_long_name_starting_with_sk_is_redacted(): void
    {
        $this->assertSame('key type [REDACTED]@openssh.com', SecretScrubber::text('key type sk-ecdsa-sha2-nistp256@openssh.com'));
    }

    public function test_a_failed_match_returns_no_unredacted_text(): void
    {
        $token = 'glpat'.'-CANARY0123456789';
        $jit = (string) ini_set('pcre.jit', '0');
        $limit = (string) ini_set('pcre.backtrack_limit', '1');
        try {
            $scrubbed = SecretScrubber::text("refused {$token} here");
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }

        $this->assertSame('', $scrubbed);
    }

    public function test_url_still_applies_the_text_rules_to_what_survives(): void
    {
        // A vendor-prefixed token sitting in the PATH — the one path-borne shape that IS
        // unambiguous — is still caught by the text pass url() composes.
        $safe = SecretScrubber::url('https://board.example/hooks/ghp_abcDEF1234567890');

        $this->assertStringNotContainsString('ghp_abcDEF1234567890', $safe);
        $this->assertStringContainsString('[REDACTED]', $safe);
    }
}
