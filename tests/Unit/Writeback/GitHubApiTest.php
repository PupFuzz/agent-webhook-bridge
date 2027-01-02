<?php

namespace Tests\Unit\Writeback;

use App\Bridge\Writeback\GitHubApi;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GitHubApiTest extends TestCase
{
    /** @return array<string, array{0: bool, 1: PsrResponse}> */
    public static function failures(): array
    {
        return [
            'a server error' => [true, new PsrResponse(502)],
            'a request timeout' => [true, new PsrResponse(408)],
            'a 429' => [true, new PsrResponse(429)],
            'a 403 whose header says rate limit' => [true, new PsrResponse(403, ['X-RateLimit-Remaining' => '0'])],
            'a 403 whose body says rate limit' => [true, new PsrResponse(403, [], '{"message":"You have exceeded a secondary rate limit"}')],
            'a 403 for a missing permission' => [false, new PsrResponse(403, [], '{"message":"Resource not accessible"}')],
            'a 404' => [false, new PsrResponse(404)],
        ];
    }

    #[DataProvider('failures')]
    public function test_it_says_whether_the_same_request_can_succeed_later(bool $expected, PsrResponse $answer): void
    {
        $this->assertSame($expected, GitHubApi::mayPassLater(new RequestException(new Response($answer))));
    }
}
