<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Closure;
use DateTimeImmutable;
use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialSource;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\CredentialHealthContract\InvalidCredentialHealthReport;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;
use Throwable;

use function in_array;
use function preg_match;

/**
 * 2.16.0 (nowo-tech/credential-health-contract): MailKit's credential health reporter, one report per Microsoft Graph
 * mailbox profile it reports (`health.graph_profiles`, default every configured profile, or the default profile with a
 * host `graph.mailbox_provider`): key `graph.app.client_secret.<profile>`, kind client secret, tenantKey null (an
 * instance credential).
 *
 * - source: `env` for the configured profiles (`graph.profiles`, values from `%env()%`), `db` for a host mailbox
 *   provider (`health.graph_source` overrides it), `none` when the profile cannot be built (not configured, a missing
 *   value);
 * - outcome: the last token requests' outcome from {@see CredentialHealthStore}, ignored when it was recorded for
 *   another secret, tenant or client id (the stored marker differs);
 * - status (contract "Status semantics"): revoked (`AADSTS7000112`), expired (`AADSTS7000222`), failing (auth, quota
 *   or three transport failures in a row), warning (source env), ok (a success within seven days), else unknown.
 *
 * No expiry date: Entra's secret end date needs a Graph call MailKit does not make (`expiresAt` stays null). No
 * outbound call, one query on the outcome table, nothing memoised, no filtering by user or request. A report the
 * contract refuses with the profile name in its label or route parameters is retried with the constant label and the
 * static parameters, else skipped and logged with a fixed message. The Gmail and delegated Graph apps are the host's
 * (MailKit runs no OAuth flow for them): they are not reported here; their mailboxes are counted by
 * {@see MailboxConnectionHealthReporter}.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class MailKitCredentialHealthReporter implements CredentialHealthReporterInterface
{
    /** Label of a Graph profile's client secret. */
    public const LABEL = 'Microsoft Graph app client secret';

    /** Values of `health.manage_route_parameter`. */
    public const ROUTE_PARAMETERS = ['profile'];

    /** Consecutive transport failures from which a credential is failing. */
    public const TRANSPORT_FAILURES_FAILING = 3;

    /** Days within which one success makes a credential ok. */
    public const OK_WITHIN_DAYS = 7;

    /**
     * @param Closure(): GraphMailboxProviderInterface $mailboxes the Graph mailbox port, built lazily (a missing
     *                                                            environment variable is a report, not an error)
     * @param list<string>|null $profiles profiles to report (null: the provider's default profile, read per call)
     * @param CredentialSource $source source of a profile that can be built
     * @param string $applicationSecret key of the credential marker (`kernel.secret`)
     * @param CredentialHealthStore|null $store outcome store (null without a DBAL connection: configuration state only)
     * @param string|null $manageRoute route of the page where a person fixes the credential (`health.manage_route`)
     * @param array<string, int|string> $manageRouteParameters its static parameters (`health.manage_route_parameters`)
     * @param string|null $manageRouteParameter `profile`: also pass the profile name (`health.manage_route_parameter`)
     */
    public function __construct(
        private Closure $mailboxes,
        private ?array $profiles,
        private CredentialSource $source,
        #[SensitiveParameter]
        private string $applicationSecret,
        private ?CredentialHealthStore $store = null,
        private ?ClockInterface $clock = null,
        private ?string $manageRoute = null,
        private array $manageRouteParameters = [],
        private ?string $manageRouteParameter = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * `mail-kit`.
     */
    public function kit(): string
    {
        return CredentialHealthKeys::KIT;
    }

    /**
     * Every reported Graph profile's client secret, configured or not.
     *
     * @return iterable<CredentialHealthReport>
     */
    public function report(): iterable
    {
        $now  = ($this->clock ?? new NativeClock())->now()->getTimestamp();
        $rows = [];
        try {
            foreach ($this->store?->rows() ?? [] as $row) {
                $rows[$row->key] = $row;
            }
        } catch (Throwable $e) {
            // The outcome table is missing or unreachable: the configuration state is still reported.
            $this->logger?->warning('Mail Kit credential health: the recorded outcomes could not be read ({exception_class}).', ['bundle' => 'NowoMailKitBundle', 'exception_class' => $e::class]);
        }
        try {
            $provider = ($this->mailboxes)();
        } catch (Throwable $e) {
            $this->logger?->warning('Mail Kit credential health: the Graph mailbox provider is unavailable ({exception_class}).', ['bundle' => 'NowoMailKitBundle', 'exception_class' => $e::class]);
            $provider = null;
        }
        $profiles = $this->profiles;
        if ($profiles === null) {
            try {
                $profiles = $provider instanceof GraphMailboxProviderInterface ? [$provider->defaultProfile()] : [];
            } catch (Throwable $e) {
                $this->logger?->warning('Mail Kit credential health: the Graph mailbox provider is unavailable ({exception_class}).', ['bundle' => 'NowoMailKitBundle', 'exception_class' => $e::class]);
                $profiles = [];
            }
        }
        $seen = [];
        foreach ($profiles as $profile) {
            $key = CredentialHealthKeys::graphProfile($profile);
            if ($key === null || isset($seen[$key])) {
                $this->logger?->warning('Mail Kit credential health: a Graph profile name does not fit a credential key (longer than 40 characters, or the same as another in lower case); it is not reported.', ['bundle' => 'NowoMailKitBundle']);

                continue;
            }
            $seen[$key] = true;
            $mailbox    = null;
            try {
                $mailbox = $provider?->mailbox($profile);
            } catch (Throwable) {
                // Not configured (or a value missing): reported with source none.
            }
            $row = $mailbox instanceof GraphMailbox ? ($rows[$key] ?? null) : null;
            if ($row instanceof CredentialHealthRow && $mailbox instanceof GraphMailbox && $row->marker !== CredentialHealthKeys::marker($mailbox, $this->applicationSecret)) {
                // Recorded for another secret, tenant or client id: cleared by the next write.
                $row = null;
            }
            $report = $this->build($key, $profile, $mailbox instanceof GraphMailbox ? $this->source : CredentialSource::None, $row, $now);
            if ($report instanceof CredentialHealthReport) {
                yield $report;
            }
        }
    }

    /**
     * The status a credential's raw fields give (contract "Status semantics").
     */
    public static function status(CredentialSource $source, ?CredentialHealthRow $row, int $now): CredentialStatus
    {
        if ($source === CredentialSource::None) {
            return CredentialStatus::Unknown;
        }
        if ($row?->revokedAt !== null) {
            return CredentialStatus::Revoked;
        }
        $category = FailureCategory::tryFrom((string) $row?->failureCategory) ?? FailureCategory::Other;
        if ($row instanceof CredentialHealthRow && $row->failedLast()) {
            if ($category === FailureCategory::Expired) {
                return CredentialStatus::Expired;
            }
            if ($category->needsAction() || $category === FailureCategory::Quota || $row->transportFailures >= self::TRANSPORT_FAILURES_FAILING) {
                return CredentialStatus::Failing;
            }
        }
        if ($source === CredentialSource::Env) {
            return CredentialStatus::Warning;
        }
        if ($row?->lastSuccessAt !== null && $row->lastSuccessAt > $now - self::OK_WITHIN_DAYS * 86_400) {
            return CredentialStatus::Ok;
        }

        return CredentialStatus::Unknown;
    }

    private function build(string $key, string $profile, CredentialSource $source, ?CredentialHealthRow $row, int $now): ?CredentialHealthReport
    {
        $failure = $row instanceof CredentialHealthRow && $row->lastFailureAt !== null ? $row : null;
        $static  = $this->manageRoute !== null ? $this->manageRouteParameters : [];
        $dynamic = $this->manageRoute !== null && $this->manageRouteParameter === 'profile' ? ['profile' => $profile] + $static : $static;
        foreach ([[self::LABEL . ' · ' . $profile, $dynamic], [self::LABEL, $static]] as [$label, $parameters]) {
            try {
                return new CredentialHealthReport(
                    key: $key,
                    kit: CredentialHealthKeys::KIT,
                    provider: CredentialHealthKeys::GRAPH_PROVIDER,
                    kind: CredentialKind::ClientSecret,
                    tenantKey: null,
                    source: $source,
                    status: self::status($source, $row, $now),
                    label: $label,
                    lastSuccessAt: self::date($row?->lastSuccessAt),
                    lastFailureAt: self::date($failure?->lastFailureAt),
                    lastFailureCategory: $failure instanceof CredentialHealthRow ? (FailureCategory::tryFrom((string) $failure->failureCategory) ?? FailureCategory::Other) : null,
                    lastFailureStatusClass: $failure?->failureStatusClass !== null && preg_match(CredentialHealthReport::STATUS_CLASS_PATTERN, $failure->failureStatusClass) === 1 ? $failure->failureStatusClass : null,
                    lastFailureCode: $failure instanceof CredentialHealthRow && in_array($failure->failureCode, TokenOutcome::CODES, true) ? $failure->failureCode : null,
                    revokedAt: self::date($row?->revokedAt),
                    manageRoute: $this->manageRoute,
                    manageRouteParameters: $parameters,
                );
            } catch (InvalidCredentialHealthReport) {
                // Fixed message, nothing of the refused value: retried once with the constant label.
            }
        }
        $this->logger?->warning('Mail Kit credential skipped from the credential health report (graph profile).', ['bundle' => 'NowoMailKitBundle']);

        return null;
    }

    private static function date(?int $timestamp): ?DateTimeImmutable
    {
        return $timestamp !== null ? new DateTimeImmutable('@' . $timestamp) : null;
    }
}
