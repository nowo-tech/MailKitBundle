<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\CredentialHealth;

use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\MailKitBundle\CredentialHealth\TokenEndpointOutcomes;
use Nowo\MailKitBundle\CredentialHealth\TokenOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TokenEndpointOutcomesTest extends TestCase
{
    /**
     * @return iterable<string, array{int, array<mixed>, FailureCategory|null, string|null, string|null}>
     */
    public static function answers(): iterable
    {
        yield 'secret expired (error_codes)' => [401, ['error' => 'invalid_client', 'error_codes' => [7000222]], FailureCategory::Expired, '4xx', 'AADSTS7000222'];
        yield 'secret expired (description only)' => [401, ['error' => 'invalid_client', 'error_description' => 'AADSTS7000222: The provided client secret keys are expired.'], FailureCategory::Expired, '4xx', 'AADSTS7000222'];
        yield 'application disabled' => [400, ['error' => 'unauthorized_client', 'error_codes' => [7000112]], FailureCategory::Revoked, '4xx', 'AADSTS7000112'];
        yield 'invalid secret' => [401, ['error' => 'invalid_client', 'error_codes' => [7000215]], FailureCategory::Auth, '4xx', 'AADSTS7000215'];
        yield 'application not found' => [400, ['error' => 'unauthorized_client', 'error_codes' => [700016]], FailureCategory::Other, '4xx', 'AADSTS700016'];
        yield 'Entra client code decides over a caller error' => [400, ['error' => 'invalid_request', 'error_codes' => [7000222]], FailureCategory::Expired, '4xx', 'AADSTS7000222'];
        yield 'invalid_client' => [401, ['error' => 'invalid_client'], FailureCategory::Auth, '4xx', 'invalid_client'];
        yield 'unauthorized_client' => [400, ['error' => 'unauthorized_client'], FailureCategory::Auth, '4xx', 'unauthorized_client'];
        yield 'quota' => [429, [], FailureCategory::Quota, '4xx', null];
        yield 'server error' => [503, ['error' => 'temporarily_unavailable'], FailureCategory::Transport, '5xx', 'temporarily_unavailable'];
        yield 'server_error on 400' => [400, ['error' => 'server_error'], FailureCategory::Transport, '4xx', 'server_error'];
        yield 'other 401' => [401, ['error' => 'something_new'], FailureCategory::Other, '4xx', null];
        yield 'unknown Entra code is not kept' => [401, ['error_codes' => [50999], 'error' => 'invalid_client'], FailureCategory::Auth, '4xx', 'invalid_client'];
        yield 'out of range status' => [0, ['error' => 'invalid_client'], FailureCategory::Auth, null, 'invalid_client'];
    }

    /**
     * @param array<mixed> $data
     */
    #[DataProvider('answers')]
    public function testClassification(int $status, array $data, ?FailureCategory $category, ?string $statusClass, ?string $code): void
    {
        $outcome = TokenEndpointOutcomes::failure($status, $data);

        self::assertInstanceOf(TokenOutcome::class, $outcome);
        self::assertFalse($outcome->success);
        self::assertSame($category, $outcome->category);
        self::assertSame($statusClass, $outcome->statusClass);
        self::assertSame($code, $outcome->code);
    }

    /**
     * @return iterable<string, array{int, array<mixed>}>
     */
    public static function callerErrors(): iterable
    {
        yield 'invalid_request (unknown tenant)' => [400, ['error' => 'invalid_request', 'error_codes' => [90002]]];
        yield 'invalid_scope on a 401' => [401, ['error' => 'invalid_scope']];
        yield 'invalid_grant' => [400, ['error' => 'invalid_grant']];
        yield 'unknown error on a 400' => [400, ['error' => 'weird']];
        yield 'no body on a 403' => [403, []];
        yield 'non-numeric code list' => [400, ['error_codes' => ['x'], 'error_description' => 'not a code']];
        yield 'zero code' => [400, ['error_codes' => [0]]];
    }

    /**
     * @param array<mixed> $data
     */
    #[DataProvider('callerErrors')]
    public function testCallerErrorsAreNotRecorded(int $status, array $data): void
    {
        self::assertNull(TokenEndpointOutcomes::failure($status, $data));
    }

    public function testTransportAndValueObject(): void
    {
        $transport = TokenEndpointOutcomes::transport();
        self::assertSame(FailureCategory::Transport, $transport->category);
        self::assertSame('none', $transport->statusClass);
        self::assertFalse($transport->isTerminal());

        $success = TokenOutcome::success();
        self::assertTrue($success->success);
        self::assertNull($success->category);
        self::assertFalse($success->isTerminal());

        $odd = TokenOutcome::failure(FailureCategory::Expired, '4XX', 'Bearer secret');
        self::assertNull($odd->statusClass);
        self::assertNull($odd->code);
        self::assertTrue($odd->isTerminal());
        self::assertTrue(TokenOutcome::failure(FailureCategory::Revoked)->isTerminal());
    }
}
