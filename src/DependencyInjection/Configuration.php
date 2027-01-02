<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\DependencyInjection;

use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\MailKitBundle\Brand\BrandedEmailHelper;
use Nowo\MailKitBundle\Brand\BrandedEmailText;
use Nowo\MailKitBundle\CredentialHealth\MailKitCredentialHealthReporter;
use Nowo\MailKitBundle\Dsn\MailerDsnValidator;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomains;
use Nowo\MailKitBundle\Graph\Inbound\InboundLimits;
use Nowo\MailKitBundle\Graph\Send\GraphSendLimits;
use Nowo\MailKitBundle\Log\SentMailCsvExporter;
use Nowo\MailKitBundle\Mailbox\Engine\OutgoingExtras;
use Nowo\MailKitBundle\Mailbox\Html\RemoteImages;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingAttachment;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Tracking\EmailTracker;
use Nowo\MailKitBundle\Tracking\TrackingBaseUrl;
use Nowo\MailKitBundle\Ui\MailKitPages;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_pad;
use function array_values;
use function explode;
use function filter_var;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function strtotime;
use function substr;
use function trim;

use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_EMAIL;
use const FILTER_VALIDATE_IP;

/**
 * Configuration tree of `nowo_mail_kit` (REQ-SF-006: strict nodes, safe defaults).
 */
final class Configuration implements ConfigurationInterface
{
    /** Extension alias / root key. */
    public const ALIAS = 'nowo_mail_kit';

    /** Default URL prefix of the admin UI (sent-mail log and the settings actions). */
    public const DEFAULT_PATH_PREFIX = '/admin/mail';

    /** brand.mode: read a nowo-tech/brand-contracts provider when one exists (spec 220 S7). */
    public const BRAND_AUTO = 'auto';

    /** brand.mode: ignore any brand provider. */
    public const BRAND_OFF = 'off';

    /** Built-in security template patterns, always applied (`EmailTracker::SECURITY_TEMPLATES`, audit NU-M2). */
    public const NEVER_TRACK_TEMPLATES = EmailTracker::SECURITY_TEMPLATES;

    /** Default `tracking.links.essential_patterns`: tracked, never blocked. */
    public const ESSENTIAL_LINK_PATTERNS = ['unsubscribe', 'preferences', 'privacy', 'legal', 'terms'];

    /** Default `tracking.machine_opens.user_agents` (case-insensitive substrings). */
    public const MACHINE_USER_AGENTS = ['bot', 'crawler', 'spider', 'preview', 'curl/', 'wget', 'python-requests', 'go-http-client', 'barracuda', 'mimecast', 'proofpoint', 'messagelabs', 'symantec', 'trendmicro', 'linkscanner', 'safelinks'];

    /** Default `tracking.machine_opens.ip_ranges`: Apple (Mail Privacy Protection prefetches through Apple's proxies). */
    public const MACHINE_IP_RANGES = ['17.0.0.0/8'];

    /** DSN schemes that run host processes or drop every message: never accepted from the settings. */
    public const FORBIDDEN_SCHEMES = ['sendmail', 'sendmail+smtp', 'native', 'null'];

    /**
     * Builds the tree.
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);
        /** @var ArrayNodeDefinition $root */
        $root = $treeBuilder->getRootNode();

        $root
            ->info('Nowo Mail Kit — runtime mailer DSN from Instance Settings, validation, test e-mail, sent-mail log.')
            ->children()
                ->arrayNode('mailer')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('decorate')
                            ->info('Decorate the framework mailer (mailer.mailer) and transports (mailer.transports) so every send resolves the DSN at runtime. false = only the MailKit services are available.')
                            ->defaultTrue()
                        ->end()
                        ->scalarNode('dsn_provider')
                            ->info('Service id implementing MailerDsnProviderInterface; null = the Instance Settings provider (mailer section).')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('sender_provider')
                            ->info('Service id implementing Sender\\SenderIdentityProviderInterface (default From / Reply-To; the Mime-typed SenderProviderInterface was removed in 2.0); null = the Instance Settings mailer section. Since 1.5.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('test_composer')
                            ->info('2.19.0: service id implementing TestMail\\TestMailComposerInterface: the host writes the content of the test e-mail (MailKit keeps the sender, recipient, tag and transport); null = the text of MailKit.')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('fallback_counts_as_ready')
                            ->info('Treat the framework transport (MAILER_DSN) as deliverable for isOutboundMailReady() when no runtime DSN is stored.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('dsn')
                    ->info('Validation of the DSNs stored from the admin UI (the framework MAILER_DSN fallback is trusted ops configuration).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('allowed_schemes')
                            ->info('DSN schemes accepted from the settings. sendmail, native and null are always refused.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue(MailerDsnValidator::DEFAULT_SCHEMES)
                            ->requiresAtLeastOneElement()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => array_intersect(self::lower($v), self::FORBIDDEN_SCHEMES) !== [])
                                ->then(static function (array $v): never {
                                    throw new InvalidConfigurationException(sprintf('nowo_mail_kit.dsn.allowed_schemes must not contain "%s": sendmail / native run host processes and null drops every message.', implode('", "', array_intersect(self::lower($v), self::FORBIDDEN_SCHEMES))));
                                })
                            ->end()
                        ->end()
                        ->arrayNode('allowed_hosts')
                            ->info('Hosts accepted even when private or local (for example an internal relay or "mailpit" in a demo). Exact, case-insensitive.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('allow_private_hosts')
                            ->info('Accept DSN hosts in private / loopback / link-local ranges (SSRF guard off). Cloud metadata hosts stay refused.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('allow_insecure_tls')
                            ->info('DEV only: accept verify_peer=0 / verify_peer_name=0 in stored DSNs (TLS certificate checks off).')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('resolve_dns')
                            ->info('Resolve DSN host names and refuse those pointing at private addresses (bounded lookup, see dns_timeout).')
                            ->defaultTrue()
                        ->end()
                        ->floatNode('dns_timeout')
                            ->info('Deadline of one DNS lookup, in seconds (REQ-RUNTIME-001).')
                            ->defaultValue(2.0)
                            ->min(0.1)
                            ->max(10.0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('sender')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('default_from')
                            ->info('Default of the mailer.from setting (null = no default: messages must set From themselves).')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || filter_var($v, FILTER_VALIDATE_EMAIL) === false))
                                ->thenInvalid('nowo_mail_kit.sender.default_from must be an e-mail address or null, got %s.')
                            ->end()
                        ->end()
                        ->scalarNode('default_from_name')
                            ->info('Default of the mailer.from_name setting.')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('require_public_domain')
                            ->info('Refuse sender addresses on non-public domains (no dot, .local, .localhost) in the settings.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('resend')
                    ->info('Optional Resend provider of the mailer settings section (provider choice, Resend API key and sender, key check); needs symfony/resend-mailer to send.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->floatNode('api_timeout')
                            ->info('Deadline of the Resend key check (GET /domains), in seconds (REQ-RUNTIME-001).')
                            ->defaultValue(10.0)
                            ->min(1.0)
                            ->max(60.0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('bootstrap')
                    ->info('One-time bootstrap values (since 1.2), read only by nowo:instance-settings:seed-from-fallbacks: map them to %env()% while migrating to DB-only mode, then remove them. Never used to send.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('mailer_dsn')
                            ->info('Copied into the mailer.dsn secret when none is stored (e.g. "%env(default::MAILER_DSN)%"); skipped when it fails the DSN validation.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('resend_api_key')
                            ->info('Copied into the mailer.resend_api_key secret when none is stored (needs resend.enabled: true; since 1.3, before: resend.api_key).')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('test_email')
                    ->info('"Send a test e-mail" actions of the settings sections and the CLI.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('rate_limit')
                            ->info('Test e-mails one user may send per rate_interval (sliding window over cache.app).')
                            ->defaultValue(5)
                            ->min(1)
                            ->max(100)
                        ->end()
                        ->scalarNode('rate_interval')
                            ->info('Window of the rate limit, a relative time such as "10 minutes".')
                            ->defaultValue('10 minutes')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || trim($v) === '' || strtotime('+' . $v, 0) === false || strtotime('+' . $v, 0) <= 0)
                                ->thenInvalid('nowo_mail_kit.test_email.rate_interval must be a relative time such as "10 minutes", got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('log')
                    ->info('Sent-mail log (one row per message: status, subject, sender, recipients, transport).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->booleanNode('map_entities')
                            ->info('1.6: add the Doctrine mapping of the log entities (SentMail, SentMailBody). false (only with enabled: false) keeps them out of your entity manager, e.g. on an XML-mapping-only DDD host; drop or purge existing log tables yourself first. Unset (null) follows log.enabled since 2.0 (it was true in 1.x): set true to keep the tables of a log you turned off mapped.')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('store_bodies')
                            ->info('Also store the HTML / text bodies (personal data; secrets passed through the redact header are masked). Off by default (privacy / GDPR).')
                            ->defaultFalse()
                        ->end()
                        ->integerNode('retention_days')
                            ->info('Rows older than this are deleted by nowo:mail-kit:log:purge (schedule it).')
                            ->defaultValue(30)
                            ->min(1)
                            ->max(3650)
                        ->end()
                        ->integerNode('purge_batch_size')
                            ->info('Rows deleted per statement by the purge (keyset batches).')
                            ->defaultValue(1000)
                            ->min(1)
                            ->max(100_000)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('personal_data')
                    ->info('1.7: GDPR export / erasure of the sent-mail log through UserKit (nowo_user_kit.personal_data): the emails_received eraser and export section, registered when enabled (opt-in), UserKit is installed and the log entities are mapped.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Opt-in: register the UserKit eraser and export provider (emails_received). Leave false when your application already erases / exports the log tables itself or must keep the log (GDPR art. 17(3)).')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('subject_resolver')
                            ->info('Service id implementing Log\\SentMailPersonalDataSubjectResolverInterface (the addresses of a user); null = original identifier when it is an e-mail, plus getEmail().')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->append($this->brandNode())
                ->append($this->graphNode())
                ->append($this->mailboxesNode())
                ->append($this->templatesNode())
                ->append($this->trackingNode())
                ->append($this->inboundMimeNode())
                ->append($this->healthNode())
                ->arrayNode('doctrine')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('table_prefix')
                            ->info('Prefix of the bundle table and index names (REQ-ORM-002): "app_" gives app_mail_kit_sent_mail.')
                            ->defaultValue('')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[A-Za-z0-9_]*$/', $v) !== 1)
                                ->thenInvalid('nowo_mail_kit.doctrine.table_prefix must contain only letters, digits and underscores, got %s.')
                            ->end()
                        ->end()
                        ->scalarNode('entity_manager')
                            ->info('Doctrine ORM entity manager name (null = default).')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('web_ui')
                    ->info('Admin UI (REQ-UI-001 / REQ-UI-003): sent-mail log pages and the POST endpoints of the settings actions.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('false = no admin UI (no routes, no controller, no settings actions); the mailer, CLI and Twig stay available.')
                            ->defaultTrue()
                        ->end()
                        ->scalarNode('path_prefix')
                            ->info('URL prefix of the admin routes; protect it with security.access_control in the host.')
                            ->defaultValue(self::DEFAULT_PATH_PREFIX)
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || trim($v, '/ ') === '' || !str_starts_with($v, '/'))
                                ->thenInvalid('nowo_mail_kit.web_ui.path_prefix must be an absolute path such as "/admin/mail", got %s.')
                            ->end()
                        ->end()
                        ->scalarNode('layout_template')
                            ->info('Layout the pages extend. Null (default) = nowo_ui_kit.layouts.admin.')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('templates')
                            ->info('Per-page template overrides (page id => template): log_index, log_show. Extend @!NowoMailKitBundle/... and override a block.')
                            ->useAttributeAsKey('page')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => array_diff(array_keys($v), array_keys(MailKitPages::TEMPLATES)) !== [])
                                ->then(static function (array $v): never {
                                    throw new InvalidConfigurationException(sprintf('Unknown nowo_mail_kit.web_ui.templates page(s) "%s"; allowed: %s.', implode('", "', array_diff(array_keys($v), array_keys(MailKitPages::TEMPLATES))), implode(', ', array_keys(MailKitPages::TEMPLATES))));
                                })
                            ->end()
                        ->end()
                        ->integerNode('page_size')
                            ->info('Rows per page of the sent-mail log (REQ-PERF-001).')
                            ->defaultValue(25)
                            ->min(5)
                            ->max(200)
                        ->end()
                        ->arrayNode('export')
                            ->info('CSV export of the sent-mail log (GET <path_prefix>/log/export, current filters and sort; streamed, formula-injection safe, no-store).')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')
                                    ->info('Expose the export route and the "Export CSV" action of the log list (same access as the list).')
                                    ->defaultTrue()
                                ->end()
                                ->integerNode('max_rows')
                                    ->info('Rows of one export at most (1 … 100 000); a longer result is truncated with a closing notice row (REQ-PERF-001). On MySQL / MariaDB (pdo_mysql buffers results) the whole result is held by the client before the first row is written.')
                                    ->defaultValue(SentMailCsvExporter::DEFAULT_MAX_ROWS)
                                    ->min(1)
                                    ->max(SentMailCsvExporter::MAX_ROWS_LIMIT)
                                ->end()
                                ->arrayNode('access_roles')
                                    ->info('Roles the export needs on top of the log access (any of them). Empty = whoever opens the log may export it.')
                                    ->scalarPrototype()->cannotBeEmpty()->end()
                                    ->defaultValue([])
                                ->end()
                                ->booleanNode('include_bodies')
                                    ->info('Offer an export with the stored text / HTML bodies (personal data). Needs log.store_bodies; never on by default.')
                                    ->defaultFalse()
                                ->end()
                                ->integerNode('body_batch_bytes')
                                    ->info('Approximate body bytes loaded with one query by an export with bodies (1 MiB … 64 MiB); bounds the memory of that export.')
                                    ->defaultValue(SentMailCsvExporter::BODY_BATCH_BYTES)
                                    ->min(1_048_576)
                                    ->max(67_108_864)
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('conflict_response')
                    ->info('REQ-RUNTIME-003 rule 6 (1.13): the answer of the bundle\'s routes to a lock conflict, deadlock or serialization failure: X-Conflict-Code CONFLICT_001 (with Retry-After) or CONFLICT_002 (part committed, no Retry-After).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('status')
                            ->info('409 (platform default) or 503 (hosts that keep a Service Unavailable answer).')
                            ->values([ConflictResponsePolicy::STATUS_CONFLICT, ConflictResponsePolicy::STATUS_SERVICE_UNAVAILABLE])
                            ->defaultValue(ConflictResponsePolicy::STATUS_CONFLICT)
                        ->end()
                        ->integerNode('retry_after')
                            ->info('Retry-After seconds of a CONFLICT_001 answer.')
                            ->defaultValue(ConflictResponsePolicy::DEFAULT_RETRY_AFTER)
                            ->min(0)
                            ->max(3600)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('security')
                    ->info('REQ-UI-002 private access of the admin UI.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('access_roles')
                            ->info('Roles that open the admin UI (any of them). Must not be empty unless access_checker is set or allow_unauthenticated is true.')
                            ->scalarPrototype()->end()
                            ->defaultValue(['ROLE_ADMIN'])
                        ->end()
                        ->scalarNode('access_checker')
                            ->info('Service id implementing MailKitAccessCheckerInterface; null = role-based default.')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('allow_unauthenticated')
                            ->info('DEV / DEMO only (refused without kernel.debug): open the UI without login.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static function (array $v): bool {
                            if (($v['allow_unauthenticated'] ?? false) === true || (is_string($v['access_checker'] ?? null) && $v['access_checker'] !== '')) {
                                return false;
                            }

                            return self::roles($v['access_roles'] ?? []) === [];
                        })
                        ->thenInvalid('nowo_mail_kit.security.access_roles must contain at least one non-empty role when no access_checker is set and allow_unauthenticated is false (an empty list would deny everybody).')
                    ->end()
                ->end()
            ->end()
            ->validate()
                // 2.0: an unset log.map_entities follows log.enabled (1.x defaulted to true).
                ->always(static function (array $v): array {
                    $v['log']['map_entities'] ??= $v['log']['enabled'];

                    return $v;
                })
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['log']['enabled'] ?? true) === true && ($v['log']['map_entities'] ?? true) === false)
                ->thenInvalid('nowo_mail_kit.log.map_entities: false needs nowo_mail_kit.log.enabled: false (the log and its admin pages use the mapped entities).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['tracking']['enabled'] ?? false) === true && ($v['mailer']['decorate'] ?? true) === false)
                ->thenInvalid('nowo_mail_kit.tracking.enabled needs nowo_mail_kit.mailer.decorate: true (mail sent through the framework transports would otherwise bypass the tracking policy and the never-track rules).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['mailboxes']['send']['on_behalf_header_on_replies'] ?? false) === true && ($v['mailboxes']['send']['on_behalf_header'] ?? null) === null)
                ->thenInvalid('nowo_mail_kit.mailboxes.send.on_behalf_header_on_replies needs mailboxes.send.on_behalf_header.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['mailboxes']['enabled'] ?? false) === true && is_string($v['mailboxes']['tracking_policy'] ?? null) && $v['mailboxes']['tracking_policy'] !== '' && ($v['tracking']['enabled'] ?? false) !== true)
                ->thenInvalid('nowo_mail_kit.mailboxes.tracking_policy needs nowo_mail_kit.tracking.enabled: true (the pixel, the link rewriter and the tracking table of Mailer sends are reused).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['web_ui']['export']['include_bodies'] ?? false) === true && ($v['log']['store_bodies'] ?? false) !== true)
                ->thenInvalid('nowo_mail_kit.web_ui.export.include_bodies needs nowo_mail_kit.log.store_bodies: true (no bodies are stored otherwise).')
            ->end();

        return $treeBuilder;
    }

    /**
     * 2.14.0 (MK-RAW-MIME): bounds of the raw-MIME reader service (`Mailbox\Mime\RawMimeReaderInterface`).
     */
    private function inboundMimeNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('inbound_mime'))->getRootNode();
        $node
            ->info('2.14.0: the bounded raw-MIME reader (Mailbox\\Mime\\RawMimeReaderInterface, public service) for raw messages from inbound webhooks or IMAP (SyncedMessage::$rawMime). Pure PHP, always registered, stateless.')
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('limits')
                    ->info('Enforced while the message is read. A larger message, more parts, deeper nesting or a larger header block refuses the message (RawMimeRejected with a reason); a larger file comes out oversized without bytes; longer bodies are cut.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_raw_bytes')->info('Largest raw message (checked first).')->defaultValue(31_457_280)->min(1024)->max(209_715_200)->end()
                        ->integerNode('max_parts')->info('Most MIME entities, multiparts included.')->defaultValue(100)->min(1)->max(10_000)->end()
                        ->integerNode('max_depth')->info('Deepest multipart nesting (the top level is 1).')->defaultValue(10)->min(1)->max(50)->end()
                        ->integerNode('max_header_bytes')->info('Largest header block (top level or of one part).')->defaultValue(262_144)->min(1024)->max(4_194_304)->end()
                        ->integerNode('max_headers')->info('Most fields in one header block.')->defaultValue(500)->min(10)->max(10_000)->end()
                        ->integerNode('max_file_bytes')->info('Largest decoded file; larger files are not decoded (oversized).')->defaultValue(15_728_640)->min(1)->max(209_715_200)->end()
                        ->integerNode('max_text_bytes')->info('Text and HTML body kept, each in all; longer bodies are cut.')->defaultValue(1_048_576)->min(1024)->max(52_428_800)->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * `health` (2.16.0, nowo-tech/credential-health-contract): the credential health reporters and the outcome table.
     */
    private function healthNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('health'))->getRootNode();
        $node
            ->info('2.16.0 (nowo-tech/credential-health-contract): report the health of the Microsoft Graph profiles\' client secrets (tag nowo.credential_health_reporter; last token request outcome in the table <prefix>mail_kit_credential_health) and the delegated mailboxes as counts (tag nowo.connection_health_reporter); CredentialRevokedEvent when Entra says a secret expired or an application was disabled.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Register the reporters and record token request outcomes (Q-CH-10: on by default; a host without a collector never calls them). Set false in when@test with dama/doctrine-test-bundle.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('connection')
                    ->info('DBAL connection name of the outcome table (null = default). Each recorded token request opens its own non-persistent session from its parameters.')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || trim($v) === ''))
                        ->thenInvalid('nowo_mail_kit.health.connection must be null or a DBAL connection name.')
                    ->end()
                ->end()
                ->variableNode('graph_profiles')
                    ->info('List of the Graph profiles to report (null = every graph.profiles entry, or the default profile with graph.mailbox_provider).')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_array($v) || !array_is_list($v) || array_filter($v, static fn (mixed $p): bool => !is_string($p) || preg_match(GraphMailbox::PROFILE_PATTERN, $p) !== 1) !== []))
                        ->thenInvalid('nowo_mail_kit.health.graph_profiles must be null or a list of profile names (letters, digits, "_", ".", "-"), got %s.')
                    ->end()
                ->end()
                ->enumNode('graph_source')
                    ->info('Source reported for a Graph profile that can be built (null = "env" for graph.profiles, "db" for graph.mailbox_provider). The contract reports source env as a warning.')
                    ->values([null, 'db', 'env'])
                    ->defaultNull()
                ->end()
                ->scalarNode('manage_route')
                    ->info('Host route name of the page where a person fixes a Graph credential (the reports\' manageRoute). null: none.')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match(CredentialHealthReport::ROUTE_PATTERN, $v) !== 1))
                        ->thenInvalid('nowo_mail_kit.health.manage_route must be a route name (letters, digits, "_", ".", ":", "-"), not a path or a URL.')
                    ->end()
                ->end()
                ->arrayNode('manage_route_parameters')
                    ->info('Static scalar parameters of health.manage_route (no secret, no person id).')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->scalarPrototype()
                        ->validate()
                            ->ifTrue(static fn (mixed $v): bool => !is_string($v) && !is_int($v))
                            ->thenInvalid('nowo_mail_kit.health.manage_route_parameters values must be strings or integers.')
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => array_filter(array_keys($v), static fn (int|string $k): bool => preg_match(CredentialHealthReport::KEY_PATTERN, (string) $k) !== 1 || preg_match('/^[0-9]+\z/', (string) $k) === 1) !== [])
                        ->thenInvalid('nowo_mail_kit.health.manage_route_parameters names must match ^[a-z0-9][a-z0-9_.:-]{0,63}$ and not be integers.')
                    ->end()
                ->end()
                ->enumNode('manage_route_parameter')
                    ->info('profile: also pass the Graph profile name as the route parameter "profile"; null (default): only the static parameters.')
                    ->values([null, ...MailKitCredentialHealthReporter::ROUTE_PARAMETERS])
                    ->defaultNull()
                ->end()
            ->end();

        return $node;
    }

    /**
     * `brand` (spec 220 S7): the optional branded e-mail layout and its CID images.
     */
    private function brandNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('brand'))->getRootNode();
        /** @var ArrayNodeDefinition $colors */
        $colors = (new TreeBuilder('colors'))->getRootNode();
        $colors
            ->info('Fallback colours of the branded layout without a brand provider: #rrggbb only (lower-cased).')
            ->addDefaultsIfNotSet();
        $children = $colors->children();
        foreach (BrandedEmailHelper::DEFAULT_COLORS as $key => $default) {
            $children
                ->scalarNode($key)
                    ->defaultValue($default)
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^#[0-9a-fA-F]{6}\z/', $v) !== 1)
                        ->thenInvalid(sprintf('nowo_mail_kit.brand.colors.%s must be a #rrggbb colour, got %%s.', $key))
                    ->end()
                    ->validate()
                        ->always(static fn (string $v): string => strtolower($v))
                    ->end()
                ->end();
        }

        $node
            ->info('Spec 220: brand name, colours and logo (CID) of the optional @NowoMailKit/email/branded_layout templates, from a nowo-tech/brand-contracts BrandProviderInterface service when the app has one. "auto" or "off" is accepted as a shorthand for mode.')
            ->addDefaultsIfNotSet()
            ->beforeNormalization()
                ->ifString()
                ->then(static fn (string $v): array => ['mode' => $v])
            ->end()
            ->children()
                ->enumNode('mode')
                    ->info('auto: use the brand provider (and its asset reader) when one exists; the values below stay the fallback. off: ignore it.')
                    ->values([self::BRAND_AUTO, self::BRAND_OFF])
                    ->defaultValue(self::BRAND_AUTO)
                ->end()
                ->scalarNode('name')
                    ->info(sprintf('Brand name printed without a provider (null: none). At most %d characters, no control or bidi characters.', BrandedEmailText::MAX_LENGTH))
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && !BrandedEmailText::isSafeName($v))
                        ->thenInvalid(sprintf('nowo_mail_kit.brand.name must be a non-blank string of at most %d characters without control or bidi characters, got %%s.', BrandedEmailText::MAX_LENGTH))
                    ->end()
                    ->validate()
                        ->ifString()
                        ->then(static fn (string $v): string => trim($v))
                    ->end()
                ->end()
                ->append($colors)
                ->integerNode('max_image_bytes')
                    ->info('Largest brand image attached to one e-mail, in bytes (a larger one is left out).')
                    ->defaultValue(BrandedEmailHelper::DEFAULT_MAX_IMAGE_BYTES)
                    ->min(1024)
                    ->max(2_097_152)
                ->end()
                ->integerNode('max_total_bytes')
                    ->info('Largest total of the brand images of one e-mail, in bytes.')
                    ->defaultValue(BrandedEmailHelper::DEFAULT_MAX_TOTAL_BYTES)
                    ->min(1024)
                    ->max(5_242_880)
                ->end()
                ->integerNode('max_image_side')
                    ->info('Longest side of a brand image, in pixels, read from the image header.')
                    ->defaultValue(BrandedEmailHelper::DEFAULT_MAX_IMAGE_SIDE)
                    ->min(16)
                    ->max(8192)
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => $v['max_image_bytes'] > $v['max_total_bytes'])
                ->thenInvalid('nowo_mail_kit.brand.max_image_bytes must not exceed nowo_mail_kit.brand.max_total_bytes.')
            ->end();

        return $node;
    }

    /**
     * `graph` (1.8, spec 229): Microsoft Graph sending from shared mailboxes with app-only credentials. Off by default.
     */
    private function graphNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('graph'))->getRootNode();
        $node
            ->info('1.8: send through Microsoft Graph (sendMail from a shared mailbox, app-only client credentials): GraphMailSender and the microsoft+graph://<profile> mailer transport. Off by default.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Register the Graph sender and the microsoft+graph mailer transport factory.')
                    ->defaultFalse()
                ->end()
                ->scalarNode('mailbox_provider')
                    ->info('Service id implementing Graph\\GraphMailboxProviderInterface (tenant, client id, secret and mailbox per profile, e.g. from encrypted host settings); null = the profiles below.')
                    ->defaultNull()
                ->end()
                ->scalarNode('default_profile')
                    ->info('Profile used when the caller names none (with the configured profiles).')
                    ->defaultValue('default')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(GraphMailbox::PROFILE_PATTERN, $v) !== 1)
                        ->thenInvalid('nowo_mail_kit.graph.default_profile must be a profile name (letters, digits, "_", ".", "-"), got %s.')
                    ->end()
                ->end()
                ->arrayNode('profiles')
                    ->info('Mailboxes by profile name. Use %env()% for every value; never commit the client secret.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('tenant_id')->info('Entra tenant id (GUID) or verified domain.')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('client_id')->info('Application (client) id of the app registration (GUID).')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('client_secret')->info('Client secret, e.g. "%env(MAIL_KIT_GRAPH_CLIENT_SECRET)%".')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('mailbox')->info('Shared mailbox address (the From of every message).')->isRequired()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static function (array $v): bool {
                            foreach (array_keys($v) as $name) {
                                if (preg_match(GraphMailbox::PROFILE_PATTERN, (string) $name) !== 1) {
                                    return true;
                                }
                            }

                            return false;
                        })
                        ->thenInvalid('nowo_mail_kit.graph.profiles names must contain only letters, digits, "_", "." and "-" (at most 64 characters).')
                    ->end()
                ->end()
                ->scalarNode('http_client')
                    ->info('HTTP client service id. Keep the decorated "http_client" so HttpLog counts the calls under the outbound provider you declare for graph.microsoft.com, login.microsoftonline.com and the upload hosts (e.g. microsoft_graph); HttpLog never records bodies, query strings or headers.')
                    ->defaultValue('http_client')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('token_cache')
                    ->info('PSR-6 cache pool service id of the access tokens (cached until 5 minutes before expiry). Use an encrypted pool (SodiumMarshaller) when the cache is shared.')
                    ->defaultValue('cache.app')
                    ->cannotBeEmpty()
                ->end()
                ->floatNode('timeout')
                    ->info('Idle deadline of one Graph / token call, in seconds (REQ-RUNTIME-001).')
                    ->defaultValue(30.0)
                    ->min(1.0)
                    ->max(300.0)
                ->end()
                ->arrayNode('draft_cleanup')
                    ->info('1.9: after an ambiguous send failure (timeout, 5xx, 429 / 503), a delayed DeleteGraphDraft message deletes the draft later only if it is still a draft and reports the outcome with an event (2.19.0). Without a bus the state is read once more at once (residual race).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('bus')->info('Messenger bus service id of the delayed clean-up (route DeleteGraphDraft to a transport that supports delays); null = no delayed clean-up.')->defaultNull()->end()
                        ->integerNode('delay_ms')->info('Delay of the clean-up message; a longer Retry-After of Graph counts instead (at most 600 s).')->defaultValue(5000)->min(1000)->max(600_000)->end()
                    ->end()
                ->end()
                ->arrayNode('upload_hosts')
                    ->info('Hosts accepted in attachment upload session URLs returned by Graph (HTTPS only, exact match).')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue(GraphApiClient::DEFAULT_UPLOAD_HOSTS)
                    ->requiresAtLeastOneElement()
                    ->validate()
                        ->always(static fn (array $v): array => self::lower($v))
                    ->end()
                ->end()
                ->arrayNode('limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_attachments')->info('Attachments of one e-mail.')->defaultValue(50)->min(0)->max(250)->end()
                        ->integerNode('max_attachment_bytes')
                            ->info('Bytes of one attachment (Graph maximum 150 MiB; Exchange default message limit 35 MiB).')
                            ->defaultValue(GraphSendLimits::DEFAULT_MAX_BYTES)
                            ->min(1)
                            ->max(GraphSendLimits::GRAPH_MAX_ATTACHMENT_BYTES)
                        ->end()
                        ->integerNode('max_message_bytes')
                            ->info('Bytes of all attachments plus the bodies of one e-mail.')
                            ->defaultValue(GraphSendLimits::DEFAULT_MAX_BYTES)
                            ->min(1)
                            ->max(1_073_741_824)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('mailbox_check')
                    ->info('2.10.0: rate limits of Graph\\Check\\GraphMailboxCheckerInterface::check(), sliding windows over cache.app: per mailbox (tenant, client id, address) and per app registration (tenant, client id; each check asks Entra for a fresh token).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('rate_limit')
                            ->info('Checks of one set of credentials per rate_interval.')
                            ->defaultValue(10)
                            ->min(1)
                            ->max(100)
                        ->end()
                        ->scalarNode('rate_interval')
                            ->info('Window of the rate limit, a relative time such as "1 minute".')
                            ->defaultValue('1 minute')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || trim($v) === '' || strtotime('+' . $v, 0) === false || strtotime('+' . $v, 0) <= 0)
                                ->thenInvalid('nowo_mail_kit.graph.mailbox_check.rate_interval must be a relative time such as "1 minute", got %s.')
                            ->end()
                        ->end()
                        ->integerNode('token_rate_limit')
                            ->info('Checks (so fresh token requests) of one app registration (tenant, client id) per token_rate_interval, whatever the mailbox address.')
                            ->defaultValue(20)
                            ->min(1)
                            ->max(200)
                        ->end()
                        ->scalarNode('token_rate_interval')
                            ->info('Window of the per-app rate limit, a relative time such as "1 minute".')
                            ->defaultValue('1 minute')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || trim($v) === '' || strtotime('+' . $v, 0) === false || strtotime('+' . $v, 0) <= 0)
                                ->thenInvalid('nowo_mail_kit.graph.mailbox_check.token_rate_interval must be a relative time such as "1 minute", got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->append($this->graphInboundNode())
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? false) === true
                    && (!is_string($v['mailbox_provider'] ?? null) || $v['mailbox_provider'] === '')
                    && !isset($v['profiles'][$v['default_profile'] ?? '']))
                ->thenInvalid('nowo_mail_kit.graph.enabled needs a mailbox_provider service or a profile named like graph.default_profile.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['inbound']['enabled'] ?? false) === true && ($v['enabled'] ?? false) !== true)
                ->thenInvalid('nowo_mail_kit.graph.inbound.enabled needs nowo_mail_kit.graph.enabled: true.')
            ->end();

        return $node;
    }

    /**
     * `graph.inbound` (1.9, spec 229 block B): change notifications, delta sweep and the host routing port. Off by default.
     */
    private function graphInboundNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('inbound'))->getRootNode();
        $node
            ->info('1.9: read mail from the Graph mailboxes (webhook + delta sweep) and hand each message, normalised, to your GraphInboundHandlerInterface. Needs symfony/messenger and a DBAL connection. Off by default.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->scalarNode('handler')
                    ->info('Service id implementing Graph\\Inbound\\GraphInboundHandlerInterface (route / quarantine / discard). Required when enabled.')
                    ->defaultNull()
                ->end()
                ->arrayNode('profiles')
                    ->info('Mailbox profiles whose inbox is read; empty = graph.default_profile.')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                    ->validate()
                        ->ifTrue(static function (array $v): bool {
                            foreach ($v as $name) {
                                if (preg_match(GraphMailbox::PROFILE_PATTERN, (string) $name) !== 1) {
                                    return true;
                                }
                            }

                            return false;
                        })
                        ->thenInvalid('nowo_mail_kit.graph.inbound.profiles must contain profile names (letters, digits, "_", ".", "-").')
                    ->end()
                ->end()
                ->scalarNode('profiles_provider')
                    ->info('Service id implementing Graph\\Inbound\\GraphInboundProfilesProviderInterface (e.g. one mailbox per organization); null = profiles above.')
                    ->defaultNull()
                ->end()
                ->scalarNode('bus')->info('Messenger bus service id that receives the fetch / sweep / renew messages (route them to an async transport).')->defaultValue('messenger.default_bus')->cannotBeEmpty()->end()
                ->scalarNode('connection')->info('DBAL connection of the inbound tables (null = default).')->defaultNull()->end()
                ->scalarNode('folder')
                    ->info('Well-known mail folder read (inbox).')
                    ->defaultValue('inbox')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[A-Za-z]{1,64}\z/', $v) !== 1)
                        ->thenInvalid('nowo_mail_kit.graph.inbound.folder must be a well-known folder name such as "inbox", got %s.')
                    ->end()
                ->end()
                ->arrayNode('webhook')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')
                            ->info('Path of the notification route (loader type nowo_mail_kit_graph_webhook). Make it public and stateless in the firewall.')
                            ->defaultValue('/hooks/mail-kit/v1/graph')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('#^/[A-Za-z0-9/_.-]{1,200}\z#', $v) !== 1)
                                ->thenInvalid('nowo_mail_kit.graph.inbound.webhook.path must be an absolute path, got %s.')
                            ->end()
                        ->end()
                        ->scalarNode('notification_url')
                            ->info('Public HTTPS URL of that route given to Graph (e.g. "https://app.example.com/hooks/mail-kit/v1/graph"); null = no subscriptions, sweep only.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match('#^https://[^/\s?\#@]+/[^\s\#]*\z#', $v) !== 1))
                                ->thenInvalid('nowo_mail_kit.graph.inbound.webhook.notification_url must be an absolute https:// URL without user info or fragment, got %s.')
                            ->end()
                        ->end()
                        ->integerNode('max_body_bytes')->info('Largest notification request read.')->defaultValue(1_048_576)->min(1024)->max(16_777_216)->end()
                        ->integerNode('max_notifications')->info('Most notifications in one request.')->defaultValue(200)->min(1)->max(1000)->end()
                        ->integerNode('rate_limit')->info('Requests with at least one valid notification accepted per minute (all together; 429 above).')->defaultValue(1200)->min(10)->max(100_000)->end()
                        ->integerNode('client_rate_limit')->info('Unverified requests (validation, rejected or malformed) accepted per minute and client IP (429 above).')->defaultValue(60)->min(1)->max(100_000)->end()
                        ->arrayNode('allowed_ips')
                            ->info('Optional source allow-list (addresses or CIDR ranges, e.g. the Microsoft 365 Graph change-notification ranges); empty = any. Behind a proxy, configure framework.trusted_proxies.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue([])
                            ->validate()
                                ->ifTrue(static function (array $v): bool {
                                    foreach ($v as $range) {
                                        if (!self::isIpRange((string) $range)) {
                                            return true;
                                        }
                                    }

                                    return false;
                                })
                                ->thenInvalid('nowo_mail_kit.graph.inbound.webhook.allowed_ips must contain IP addresses or CIDR ranges (e.g. "203.0.113.0/24", "2001:db8::/32").')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('subscriptions')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('lifetime_minutes')->info('Lifetime requested for a subscription (Graph maximum for messages: 10070).')->defaultValue(4320)->min(60)->max(10_070)->end()
                        ->integerNode('renew_before_minutes')->info('Renew when the subscription expires within this many minutes.')->defaultValue(1440)->min(15)->max(10_000)->end()
                    ->end()
                ->end()
                ->arrayNode('sweep')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('initial_window')
                            ->info('ISO 8601 duration read back by the first sweep of a profile (an existing inbox is not imported).')
                            ->defaultValue('P2D')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^P(?:\d+D|T\d+H|\d+DT\d+H)\z/', $v) !== 1)
                                ->thenInvalid('nowo_mail_kit.graph.inbound.sweep.initial_window must be an ISO 8601 duration in days / hours such as "P2D" or "PT12H", got %s.')
                            ->end()
                        ->end()
                        ->integerNode('page_size')->defaultValue(50)->min(1)->max(1000)->end()
                        ->integerNode('max_pages')->info('Pages read by one sweep run (the next run resumes).')->defaultValue(20)->min(1)->max(1000)->end()
                    ->end()
                ->end()
                ->booleanNode('allow_remote_images')
                    ->info('Keep http(s) image sources in the sanitised HTML (lets senders track readers). Off: only cid: images of the message.')
                    ->defaultFalse()
                ->end()
                ->integerNode('retention_days')->info('Idempotency records kept (purged after each sweep).')->defaultValue(30)->min(1)->max(3650)->end()
                ->integerNode('stale_claim_seconds')->info('A message claimed this long ago and never finished is processed again.')->defaultValue(900)->min(60)->max(86_400)->end()
                ->arrayNode('limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_message_bytes')->info('Bytes of the Graph message JSON (headers and body).')->defaultValue(4_194_304)->min(65_536)->max(67_108_864)->end()
                        ->integerNode('max_attachments')->defaultValue(20)->min(0)->max(250)->end()
                        ->integerNode('max_attachment_bytes')->defaultValue(26_214_400)->min(1)->max(157_286_400)->end()
                        ->integerNode('max_total_attachment_bytes')->defaultValue(52_428_800)->min(1)->max(1_073_741_824)->end()
                        ->integerNode('max_html_bytes')->info('Bytes of HTML passed to the sanitizer (longer: cut).')->defaultValue(1_048_576)->min(1024)->max(16_777_216)->end()
                        ->arrayNode('allowed_types')
                            ->info('Attachment content types accepted, as detected from the bytes (fnmatch patterns such as "image/*").')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue(InboundLimits::DEFAULT_ALLOWED_TYPES)
                            ->validate()
                                ->always(static fn (array $v): array => self::lower($v))
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['retention_days'] ?? 30) * 86_400 <= self::durationSeconds((string) ($v['sweep']['initial_window'] ?? 'P2D')) + 86_400)
                ->thenInvalid('nowo_mail_kit.graph.inbound.retention_days must exceed graph.inbound.sweep.initial_window by more than one day (records of messages the first sweep can see again must still exist).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? false) === true && (!is_string($v['handler'] ?? null) || $v['handler'] === ''))
                ->thenInvalid('nowo_mail_kit.graph.inbound.enabled needs graph.inbound.handler (your GraphInboundHandlerInterface service).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['internal_sender']['enabled'] ?? false) === true && ($v['enabled'] ?? false) !== true)
                ->thenInvalid('nowo_mail_kit.graph.inbound.internal_sender.enabled needs nowo_mail_kit.graph.inbound.enabled: true.')
            ->end();
        $node->children()->append($this->internalSenderNode())->end();

        return $node;
    }

    /**
     * `graph.inbound.internal_sender` (2.15.0, spec 010): the opt-in internal-sender verdict of Graph inbound messages.
     */
    private function internalSenderNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('internal_sender'))->getRootNode();
        $node
            ->info('2.15.0: GraphInboundMessage::$internalSender — "internal" when Exchange Online of the mailbox\'s tenant stamped the message AuthAs Internal (Originating, AuthSource under a trusted suffix) and the From (and a different Sender) domain is one of the tenant\'s verified e-mail domains (GET /domains, application permission Domain.Read.All). Never a DMARC pass. Off by default: no Graph call, verdict none / disabled.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->scalarNode('accepted_domains_provider')
                    ->info('Service id of a Graph\\Inbound\\Domain\\AcceptedDomainsProviderInterface; null = the Graph adapter (GET /domains). Always wrapped by the cache.')
                    ->defaultNull()
                ->end()
                ->scalarNode('cache_pool')
                    ->info('PSR-6 pool service id of the accepted-domain lists (one entry per tenant). A pool shared by every pod is recommended; whoever can write it can add a domain, so use a dedicated pool.')
                    ->defaultValue('cache.app')
                    ->cannotBeEmpty()
                ->end()
                ->integerNode('cache_ttl')->info('Seconds a list is used (checked against the clock; never served stale).')->defaultValue(3600)->min(300)->max(86_400)->end()
                ->integerNode('failure_backoff')->info('Seconds without a new Graph refresh after a failure (verdicts still fail closed: domains_unavailable).')->defaultValue(60)->min(10)->max(900)->end()
                ->booleanNode('require_originating')->info('Also require X-MS-Exchange-Organization-MessageDirectionality: Originating.')->defaultTrue()->end()
                ->arrayNode('auth_source_suffixes')
                    ->info('X-MS-Exchange-Organization-AuthSource must end with one of these (leading dot required: a label boundary). Not empty. A sanity check only, not proof: external and cross-tenant mail has a .prod.outlook.com AuthSource too.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['.prod.outlook.com'])
                    ->validate()
                        ->always(static fn (array $v): array => self::lower($v))
                    ->end()
                    ->validate()
                        ->ifTrue(static function (array $v): bool {
                            if ($v === []) {
                                return true;
                            }
                            foreach ($v as $suffix) {
                                if (!is_string($suffix) || !str_starts_with($suffix, '.') || AcceptedDomains::normalize(substr($suffix, 1)) !== substr($suffix, 1)) {
                                    return true;
                                }
                            }

                            return false;
                        })
                        ->thenInvalid('nowo_mail_kit.graph.inbound.internal_sender.auth_source_suffixes must list host-name suffixes with a leading dot (such as ".prod.outlook.com"), at least one.')
                    ->end()
                ->end()
                ->arrayNode('auth_mechanisms')
                    ->info('Optional allow-list of X-MS-Exchange-Organization-AuthMechanism values (2 hex digits; "04" was seen on internal Outlook mail of one tenant, probe P-1); empty = any.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                    ->validate()
                        ->always(static fn (array $v): array => self::lower($v))
                    ->end()
                    ->validate()
                        ->ifTrue(static function (array $v): bool {
                            foreach ($v as $mechanism) {
                                if (!is_string($mechanism) || preg_match('/^[0-9a-f]{2}\z/', $mechanism) !== 1) {
                                    return true;
                                }
                            }

                            return false;
                        })
                        ->thenInvalid('nowo_mail_kit.graph.inbound.internal_sender.auth_mechanisms must contain 2-hex-digit values such as "04".')
                    ->end()
                ->end()
                ->booleanNode('require_email_service')->info('Keep only domains whose supportedServices contains Email.')->defaultTrue()->end()
                ->integerNode('max_domains')->info('Most /domains entries read; more = too_many, fail closed.')->defaultValue(1000)->min(1)->max(10_000)->end()
            ->end();

        return $node;
    }

    /**
     * `mailboxes` (2.5.0, design docs/design/DELEGATED_MAILBOXES.md): sync of people's own Outlook mailboxes through
     * Microsoft Graph delegated tokens the host provides (MailKit runs no OAuth flow). Off by default.
     */
    private function mailboxesNode(): ArrayNodeDefinition
    {
        $window = static fn (string $name, string $default, string $info): NodeDefinition => (new TreeBuilder($name, 'scalar'))->getRootNode()
            ->info($info)
            ->defaultValue($default)
            ->validate()
                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(MailboxSettings::WINDOW_PATTERN, $v) !== 1)
                ->thenInvalid('nowo_mail_kit.mailboxes.sync.' . $name . ' must be an ISO 8601 duration in days and / or hours such as "P7D", got %s.')
            ->end();
        $bucket = static fn (string $name, int $limit, string $info): ArrayNodeDefinition => (new TreeBuilder($name))->getRootNode()
            ->info($info)
            ->addDefaultsIfNotSet()
            ->children()
                ->integerNode('limit')->defaultValue($limit)->min(1)->max(100_000)->end()
                ->scalarNode('interval')
                    ->defaultValue('1 minute')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[1-9]\d{0,5} (?:second|minute|hour|day)s?\z/', $v) !== 1)
                        ->thenInvalid('A rate limit interval must read like "1 minute" or "10 seconds", got %s.')
                    ->end()
                ->end()
            ->end();
        $service = static fn (string $name, string $info): NodeDefinition => (new TreeBuilder($name, 'scalar'))->getRootNode()->info($info)->defaultNull();

        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('mailboxes'))->getRootNode();
        $node
            ->info('2.5.0: sync the folders people follow in their own Outlook mailbox (Microsoft Graph, delegated tokens from your MailboxTokenProviderInterface) into your MailboxMessageSinkInterface, and send from it; 2.6.0: send-only Gmail mailboxes; 2.12.0: read-only IMAP mailboxes. Needs symfony/messenger, symfony/html-sanitizer, ext-fileinfo and a DBAL connection. Off by default.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->info('Register the ports, services, Messenger handlers, commands and the webhook route loader.')->defaultFalse()->end()
                ->append($service('token_provider', 'Required: service id implementing Mailbox\\Port\\MailboxTokenProviderInterface (the current access token of a mailbox; MailKit never stores it).'))
                ->append($service('directory', 'Required: service id implementing Mailbox\\Port\\MailboxDirectoryInterface (address, followed folders, pause).'))
                ->append($service('sink', 'Required: service id implementing Mailbox\\Port\\MailboxMessageSinkInterface (idempotent by mailbox id + provider message id).'))
                ->append($service('exclusion_policy', 'Optional: service id implementing Mailbox\\Port\\MailboxExclusionPolicyInterface; null = keep every message.'))
                ->append($service('call_observer', 'Optional: service id implementing Mailbox\\Port\\MailboxCallObserverInterface (metering per mailbox); null = none.'))
                ->append($service('message_index', 'Optional: service id implementing Mailbox\\Port\\MailboxMessageIndexInterface (which messages of a change page you already store in that folder: they are not fetched again); null = fetch every changed message.'))
                ->append($service('tracking_policy', '2.11.0, optional: service id implementing Mailbox\\Port\\MailboxTrackingPolicyInterface (open pixel / link rewriting of a message sent from a mailbox, with tracking.enabled); null = mailbox sends are never tracked.'))
                ->append($service('writer_resolver', '2.11.0, optional: service id implementing Mailbox\\Port\\MailboxWriterResolverInterface (the writer ids of a UserKit user for the mailbox_writers export and erasure); null = getId().'))
                ->append($service('signature_provider', '2.11.0, optional: service id implementing Mailbox\\Port\\MailboxSignatureProviderInterface (signature of a message written on the owner\'s behalf); null = no signature.'))
                ->scalarNode('http_client')
                    ->info('HTTP client service id. Keep the decorated "http_client" so HttpLog counts the calls under the outbound provider you declare for graph.microsoft.com (it never records bodies, query strings or headers).')
                    ->defaultValue('http_client')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('connection')->info('DBAL connection of the mailbox tables (null = default).')->defaultNull()->end()
                ->scalarNode('bus')->info('Messenger bus service id that receives the sync / fetch / renew messages (route them to an async transport).')->defaultValue('messenger.default_bus')->cannotBeEmpty()->end()
                ->floatNode('timeout')->info('Idle deadline of one provider call, in seconds (REQ-RUNTIME-001).')->defaultValue(30.0)->min(1.0)->max(300.0)->end()
                ->integerNode('max_folders')->info('Most followed folders per mailbox.')->defaultValue(10)->min(1)->max(MailboxSettings::MAX_FOLDERS)->end()
                ->arrayNode('folder_tree')
                    ->info('2.13.0: limits of one MailboxFolderReaderInterface::tree() call; reaching one cuts the list (MailboxFolderTree::$truncated).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_folders')->info('Most folders listed.')->defaultValue(500)->min(1)->max(5000)->end()
                        ->integerNode('max_depth')->info('Levels listed (1 = top-level folders only).')->defaultValue(10)->min(1)->max(50)->end()
                        ->integerNode('max_calls')->info('Most provider calls, besides the account check (one for the well-known names, then one per folder with children and per page of 100).')->defaultValue(50)->min(2)->max(500)->end()
                        ->integerNode('max_seconds')->info('Longest time of the listing, in seconds; each call is also cut at the time left.')->defaultValue(20)->min(1)->max(120)->end()
                    ->end()
                ->end()
                ->arrayNode('sync')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($window('initial_window', 'P7D', 'Window of a folder\'s first sweep (a mailbox may ask for another one up to max_initial_window).'))
                        ->append($window('max_initial_window', 'P90D', 'Longest window a mailbox may ask for.'))
                        ->append($window('resync_window', 'P7D', 'Window of the sweep after a lost cursor.'))
                        ->integerNode('page_size')->defaultValue(50)->min(1)->max(1000)->end()
                        ->integerNode('max_pages_per_run')->info('Pages one sweep reads; a longer backlog continues in the next enqueued sweep.')->defaultValue(20)->min(1)->max(1000)->end()
                        ->integerNode('lease_seconds')->info('Lease of a folder sweep (extended after every page); a crashed worker\'s lease expires after this.')->defaultValue(120)->min(30)->max(3600)->end()
                    ->end()
                ->end()
                ->arrayNode('limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_message_bytes')->info('Bytes of one Graph message read (JSON with body and headers); larger ones reach the sink oversized, without body.')->defaultValue(26_214_400)->min(65_536)->max(157_286_400)->end()
                        ->integerNode('max_html_bytes')->info('Bytes of HTML passed to the sanitiser (longer: cut).')->defaultValue(1_048_576)->min(1024)->max(16_777_216)->end()
                        ->integerNode('max_attachment_bytes')->info('Ceiling of MailboxAttachmentReaderInterface::open($maxBytes).')->defaultValue(26_214_400)->min(1)->max(157_286_400)->end()
                    ->end()
                ->end()
                ->arrayNode('html')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('remote_images')
                            ->info('blocked: remote image URLs move to data-mail-kit-remote-src (show them through your image proxy); dropped: removed; allowed: kept (tracking pixels reach the sender).')
                            ->values([RemoteImages::Blocked->value, RemoteImages::Dropped->value, RemoteImages::Allowed->value])
                            ->defaultValue(RemoteImages::Blocked->value)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('send')
                    ->info('2.5.0: sending from a delegated mailbox (MailboxSenderInterface): draft + send, a mandatory idempotency key per message.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('stale_claim_seconds')->info('A send without progress for this long may be taken over (and an ambiguous one reconciled by its draft state). Must exceed 8 x timeout: a provider call (max_duration 4 x timeout) and its retry with a fresh token must be over before another worker reads the draft state.')->defaultValue(300)->min(30)->max(3600)->end()
                        ->scalarNode('retention')
                            ->info('Settled send rows are deleted by nowo:mail-kit:mailbox:purge after this ISO 8601 duration; a key reused after that is sent again.')
                            ->defaultValue('P7D')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(MailboxSettings::WINDOW_PATTERN, $v) !== 1)
                                ->thenInvalid('nowo_mail_kit.mailboxes.send.retention must be an ISO 8601 duration in days and / or hours such as "P7D", got %s.')
                            ->end()
                        ->end()
                        ->integerNode('max_recipients')->info('Most recipients (To + Cc + Bcc) of one message.')->defaultValue(100)->min(1)->max(OutgoingMailboxMail::MAX_RECIPIENTS)->end()
                        ->integerNode('max_attachments')->info('Most attachments of one message.')->defaultValue(50)->min(0)->max(OutgoingMailboxMail::MAX_ATTACHMENTS)->end()
                        ->integerNode('max_attachment_bytes')->info('Largest attachment (upload sessions from 2.9 MB; Graph allows 150 MiB).')->defaultValue(36_700_160)->min(1)->max(OutgoingAttachment::MAX_BYTES)->end()
                        ->integerNode('max_message_bytes')->info('Bodies plus attachments of one message (Exchange applies its own limit too, 35 MB by default).')->defaultValue(36_700_160)->min(1024)->max(1_073_741_824)->end()
                        ->integerNode('max_html_bytes')->info('Largest HTML body (it is sanitised; a new message\'s MIME stays under 2.9 MB).')->defaultValue(1_048_576)->min(1024)->max(2_000_000)->end()
                        ->integerNode('max_text_bytes')->info('Largest text body.')->defaultValue(1_048_576)->min(1024)->max(2_000_000)->end()
                        ->integerNode('max_attempts')->info('Takeovers of one key (reconciles of an ambiguous submit) before its outcome is reported unknown; it is never sent again.')->defaultValue(5)->min(1)->max(20)->end()
                        ->scalarNode('writer_retention')
                            ->info('2.11.0: writers of sends made on behalf recorded longer ago than this ISO 8601 duration are deleted by nowo:mail-kit:mailbox:purge; null = kept while the message exists (deleted with an erasure, disconnect() or when the sweep finds the sent message deleted). Not tied to retention.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match(MailboxSettings::WINDOW_PATTERN, $v) !== 1))
                                ->thenInvalid('nowo_mail_kit.mailboxes.send.writer_retention must be null or an ISO 8601 duration in days and / or hours such as "P365D", got %s.')
                            ->end()
                        ->end()
                        ->booleanNode('on_behalf_header_on_replies')
                            ->info('2.11.0: also set on_behalf_header on Microsoft Graph reply / reply all / forward drafts (internetMessageHeaders of createReply…). Off by default: check it on your tenant first; a refusal (400) fails the send for good (MailboxSendFailed "refused:…").')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('on_behalf_header')
                            ->info('2.11.0: header ("X-…") that carries the writer\'s display name of a message sent on the owner\'s behalf (OutgoingMailboxMail::$onBehalfOf); null = none. The From stays the mailbox.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match(OutgoingExtras::HEADER_PATTERN, $v) !== 1))
                                ->thenInvalid('nowo_mail_kit.mailboxes.send.on_behalf_header must be null or a header name "X-" followed by 1 to 64 letters, digits or dashes, got %s.')
                            ->end()
                        ->end()
                        ->arrayNode('sent_copy')
                            ->info('The copy of each sent message delivered to the sink (MessageOrigin::SentCopy), whether Sent Items is followed or not.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('delay_ms')->info('Delay of the DeliverSentCopy message after a send, and between its tries.')->defaultValue(5000)->min(0)->max(600_000)->end()
                                ->integerNode('attempts')->info('Tries while the provider has not filed the sent message yet.')->defaultValue(3)->min(1)->max(10)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('graph')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('Microsoft Graph delegated provider (scopes Mail.ReadWrite, Mail.Send, offline_access, User.Read).')->defaultFalse()->end()
                        ->scalarNode('renew_before')
                            ->info('Renew a subscription that expires within this ISO 8601 duration (subscriptions live just under 7 days).')
                            ->defaultValue('P1D')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(MailboxSettings::WINDOW_PATTERN, $v) !== 1 || self::durationSeconds($v) >= 6 * 86_400)
                                ->thenInvalid('nowo_mail_kit.mailboxes.graph.renew_before must be an ISO 8601 duration in days / hours shorter than 6 days, got %s.')
                            ->end()
                        ->end()
                        ->arrayNode('upload_hosts')
                            ->info('Hosts accepted for attachment upload session URLs of the send path (exact, HTTPS on 443; never given the token).')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^(?=.{1,253}\\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}\\z/', $v) !== 1)
                                    ->thenInvalid('nowo_mail_kit.mailboxes.graph.upload_hosts must contain lower-case host names, got %s.')
                                ->end()
                            ->end()
                            ->defaultValue(GraphApiClient::DEFAULT_UPLOAD_HOSTS)
                            ->requiresAtLeastOneElement()
                        ->end()
                        ->enumNode('outbound_url_guard')
                            ->info('Pin graph.microsoft.com to the public address OutboundUrlGuard resolves: auto = when the OutboundUrlGuard bundle is enabled, required = fail the build without it, off.')
                            ->values(['auto', 'required', 'off'])
                            ->defaultValue('auto')
                        ->end()
                        ->arrayNode('webhook')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('path')
                                    ->info('Path of the notification route (loader type nowo_mail_kit_mailbox_webhook). Make it public and stateless in the firewall, outside the HTTP log.')
                                    ->defaultValue('/hooks/mail-kit/v1/mailbox/graph')
                                    ->validate()
                                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('#^/[A-Za-z0-9/_.-]{1,200}\z#', $v) !== 1)
                                        ->thenInvalid('nowo_mail_kit.mailboxes.graph.webhook.path must be an absolute path, got %s.')
                                    ->end()
                                ->end()
                                ->scalarNode('notification_url')
                                    ->info('Public HTTPS URL of that route given to Graph; null = no subscriptions, sweep only.')
                                    ->defaultNull()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match('#^https://[^/\s?\#@]+/[^\s\#]*\z#', $v) !== 1))
                                        ->thenInvalid('nowo_mail_kit.mailboxes.graph.webhook.notification_url must be an absolute https:// URL without user info or fragment, got %s.')
                                    ->end()
                                ->end()
                                ->integerNode('max_body_bytes')->info('Largest notification request read.')->defaultValue(1_048_576)->min(1024)->max(16_777_216)->end()
                                ->integerNode('max_notifications')->info('Most notifications in one request.')->defaultValue(200)->min(1)->max(1000)->end()
                                ->arrayNode('allowed_ips')
                                    ->info('Optional source allow-list (addresses or CIDR ranges); empty = any. Behind a proxy, configure framework.trusted_proxies.')
                                    ->scalarPrototype()->cannotBeEmpty()->end()
                                    ->defaultValue([])
                                    ->validate()
                                        ->ifTrue(static function (array $v): bool {
                                            foreach ($v as $range) {
                                                if (!self::isIpRange((string) $range)) {
                                                    return true;
                                                }
                                            }

                                            return false;
                                        })
                                        ->thenInvalid('nowo_mail_kit.mailboxes.graph.webhook.allowed_ips must contain IP addresses or CIDR ranges.')
                                    ->end()
                                ->end()
                                ->append($bucket('rate_limit', 600, 'Requests with at least one valid notification accepted per interval (all together; 429 above).'))
                                ->append($bucket('client_rate_limit', 60, 'Unverified requests accepted per interval and client IP (429 above).'))
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('imap')
                    ->info('2.12.0: IMAP mailboxes, READ-ONLY (sending stays on the Mailer): one folder per mailbox swept by UID, each kept message flagged \\Seen and moved to a processed folder. Needs webklex/php-imap (pure PHP, no ext-imap).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('IMAP provider (MailboxProvider::Imap) and the Test connection probe (ImapConnectionProbeInterface).')->defaultFalse()->end()
                        ->append($service('account_provider', 'Required with enabled: service id implementing Mailbox\\Port\\MailboxImapAccountProviderInterface (server, port, TLS mode, user, password from your encrypted settings, folders).'))
                        ->arrayNode('allowed_hosts')
                            ->info('Env-only: IMAP servers accepted even on a private address (exact host names, case-insensitive). Cloud-metadata addresses are always refused.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('allow_private')->info('Env-only: accept IMAP servers on private, loopback or link-local addresses (development only). Cloud metadata stays refused.')->defaultFalse()->end()
                        ->integerNode('connect_timeout')->info('Seconds to open a connection (TCP and TLS).')->defaultValue(10)->min(1)->max(60)->end()
                        ->integerNode('read_timeout')->info('Seconds of silence tolerated on every later read.')->defaultValue(30)->min(1)->max(300)->end()
                        ->integerNode('operation_timeout')->info('Seconds one IMAP operation (connect, login, commands, reads) may take in all; then it fails and is retried.')->defaultValue(120)->min(10)->max(900)->end()
                        ->integerNode('max_uids_per_run')->info('Most message UIDs one IMAP listing keeps (the lowest from the cursor); a larger folder is listed over later runs.')->defaultValue(100_000)->min(1000)->max(1_000_000)->end()
                        ->integerNode('max_parse_bytes')->info('Largest message given to the MIME parser; a larger one is delivered with its headers only (like an oversized one) and acknowledged.')->defaultValue(10_485_760)->min(65_536)->max(67_108_864)->end()
                        ->booleanNode('parse_isolation')->info('Run the MIME parse of each message in a child PHP process with hard CPU-time and memory limits (needs proc_open() and a PHP CLI binary; otherwise it runs in process, with a warning).')->defaultTrue()->end()
                        ->integerNode('parse_timeout')->info('Seconds of CPU time (and of wall clock) the isolated MIME parse of one message may take; then the message keeps its headers only.')->defaultValue(10)->min(1)->max(120)->end()
                        ->scalarNode('php_binary')->info('PHP CLI binary for the isolated MIME parse (null: this binary under the CLI, else "php" on the PATH).')->defaultNull()->end()
                        ->floatNode('dns_timeout')->info('Deadline of the server name lookup, in seconds.')->defaultValue(2.0)->min(0.1)->max(30.0)->end()
                    ->end()
                ->end()
                ->arrayNode('gmail')
                    ->info('2.6.0 (owner decision D-20261124-09): Gmail mailboxes are SEND-ONLY. Your OAuth flow requests exactly "openid email https://www.googleapis.com/auth/gmail.send" (Mailbox\\Gmail\\GmailScopes::REQUESTED); no gmail.readonly, no inbox, no sync, no sent copy.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('Gmail send-only provider (MailboxSenderInterface, new messages only).')->defaultFalse()->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? false) === true && (!is_string($v['token_provider'] ?? null) || $v['token_provider'] === '' || !is_string($v['directory'] ?? null) || $v['directory'] === '' || !is_string($v['sink'] ?? null) || $v['sink'] === ''))
                ->thenInvalid('nowo_mail_kit.mailboxes.enabled needs mailboxes.token_provider, mailboxes.directory and mailboxes.sink (your port services).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['graph']['enabled'] ?? false) === true && ($v['enabled'] ?? false) !== true)
                ->thenInvalid('nowo_mail_kit.mailboxes.graph.enabled needs nowo_mail_kit.mailboxes.enabled: true.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['gmail']['enabled'] ?? false) === true && ($v['enabled'] ?? false) !== true)
                ->thenInvalid('nowo_mail_kit.mailboxes.gmail.enabled needs nowo_mail_kit.mailboxes.enabled: true.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['imap']['enabled'] ?? false) === true && ($v['enabled'] ?? false) !== true)
                ->thenInvalid('nowo_mail_kit.mailboxes.imap.enabled needs nowo_mail_kit.mailboxes.enabled: true.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['imap']['enabled'] ?? false) === true && (!is_string($v['imap']['account_provider'] ?? null) || $v['imap']['account_provider'] === ''))
                ->thenInvalid('nowo_mail_kit.mailboxes.imap.enabled needs mailboxes.imap.account_provider (your MailboxImapAccountProviderInterface service).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => self::durationSeconds((string) ($v['sync']['initial_window'] ?? 'P7D')) > self::durationSeconds((string) ($v['sync']['max_initial_window'] ?? 'P90D'))
                    || self::durationSeconds((string) ($v['sync']['resync_window'] ?? 'P7D')) > self::durationSeconds((string) ($v['sync']['max_initial_window'] ?? 'P90D')))
                ->thenInvalid('nowo_mail_kit.mailboxes.sync.initial_window and sync.resync_window must not exceed sync.max_initial_window.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => (int) ($v['send']['stale_claim_seconds'] ?? 300) <= 8 * (float) ($v['timeout'] ?? 30.0))
                ->thenInvalid('nowo_mail_kit.mailboxes.send.stale_claim_seconds must exceed 8 x mailboxes.timeout (a submit and its retry must be over before its draft state is read by another worker).')
            ->end();

        return $node;
    }

    /**
     * `templates` (2.7.0, docs/TEMPLATES.md "Stored e-mail templates"): editable stored templates and snippets with
     * personal / shared scopes and the closed placeholder registry. Off by default: no table, service or command.
     */
    private function templatesNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('templates'))->getRootNode();
        $node
            ->info('2.7.0: stored e-mail templates and snippets (personal / shared, per tenant and locale) rendered with a closed placeholder registry (no Twig evaluation). Needs symfony/html-sanitizer and a DBAL connection. Off by default.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->info('Register the store, the library, the renderer, the GDPR port and the schema command.')->defaultFalse()->end()
                ->scalarNode('permission')->info('Service id implementing Template\\Port\\TemplatePermissionInterface (who may use personal templates, use shared ones, manage shared ones); null = deny everything.')->defaultNull()->end()
                ->scalarNode('owner_resolver')->info('Service id implementing Template\\Port\\TemplateOwnerResolverInterface (the owner references of a user); required for the UserKit GDPR bridge (personal_data.enabled with UserKit).')->defaultNull()->end()
                ->scalarNode('connection')->info('DBAL connection of the template table (null = default).')->defaultNull()->end()
                ->integerNode('max_body_bytes')->info('Bytes of each body (HTML, text) a template or snippet may store.')->defaultValue(262_144)->min(1024)->max(1_048_576)->end()
                ->integerNode('max_output_bytes')->info('Bytes of each rendered body (HTML, text) after substitution; larger renders are refused.')->defaultValue(1_048_576)->min(1024)->max(4_194_304)->end()
                ->integerNode('max_placeholders')->info('Placeholder occurrences one template or snippet may hold (subject and bodies together).')->defaultValue(200)->min(1)->max(2000)->end()
                ->integerNode('max_per_scope')->info('Rows per tenant, kind and scope (per owner for personal rows); also what a list returns per scope.')->defaultValue(500)->min(1)->max(10_000)->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => (int) ($v['max_body_bytes'] ?? 0) > (int) ($v['max_output_bytes'] ?? 0))
                ->thenInvalid('nowo_mail_kit.templates.max_body_bytes must not exceed templates.max_output_bytes.')
            ->end();

        return $node;
    }

    /**
     * `tracking` (1.10, Beacon spec 230 block B): open pixel and click link rewriting. Off by default.
     */
    private function trackingNode(): ArrayNodeDefinition
    {
        $listOfStrings = static function (string $name, string $info, array $default): ArrayNodeDefinition {
            /** @var ArrayNodeDefinition $node */
            $node = (new TreeBuilder($name))->getRootNode();
            $node->info($info)->scalarPrototype()->cannotBeEmpty()->end()->defaultValue($default);

            return $node;
        };
        $days = static fn (mixed $v): bool => !is_string($v) || preg_match('/^P(\d{1,4})D\z/', $v, $m) !== 1 || (int) $m[1] < 1 || (int) $m[1] > 3650;

        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('tracking'))->getRootNode();
        $node
            ->info('1.10: open pixel and click tracking of outgoing e-mail (host policy per template and recipient). Off by default: nothing is registered.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->scalarNode('policy')
                    ->info('Service id implementing Tracking\\EmailTrackingPolicyInterface (which templates and recipients are tracked). Required when enabled.')
                    ->defaultNull()
                ->end()
                ->scalarNode('link_rewriter')
                    ->info('Service id implementing Tracking\\EmailLinkRewriterInterface (e.g. short links of kind "email"); null = links are kept, only the pixel is added.')
                    ->defaultNull()
                ->end()
                ->scalarNode('link_filter')
                    ->info('Service id implementing Tracking\\TrackableLinkFilterInterface; null = the links.allowed_hosts / allowed_path_prefixes allow-list.')
                    ->defaultNull()
                ->end()
                ->scalarNode('recipient_resolver')
                    ->info('Service id implementing Tracking\\TrackingRecipientResolverInterface (recipient ids of a UserKit user, GDPR bridge); null = getId().')
                    ->defaultNull()
                ->end()
                ->scalarNode('public_base_url')
                    ->info('Absolute https URL of the application the pixel is served from (e.g. "https://app.example.com" or "%env(DEFAULT_URI)%", an env value is re-checked when first used); required when enabled (Messenger workers have no request).')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && $v !== '' && !TrackingBaseUrl::isPlaceholder($v) && !TrackingBaseUrl::isValid($v))
                        ->thenInvalid('nowo_mail_kit.tracking.public_base_url must be an absolute http(s) URL without user info, query or fragment, got %s.')
                    ->end()
                    ->validate()
                        ->ifString()
                        ->then(static fn (string $v): string => rtrim($v, '/'))
                    ->end()
                ->end()
                ->scalarNode('path_prefix')
                    ->info('Path prefix of the pixel route (loader type nowo_mail_kit_tracking): <prefix>/{token}.gif.')
                    ->defaultValue('/e/o')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('#^(/[A-Za-z0-9_.-]{1,64}){1,8}\z#', $v) !== 1)
                        ->thenInvalid('nowo_mail_kit.tracking.path_prefix must be an absolute path such as "/e/o", got %s.')
                    ->end()
                ->end()
                ->scalarNode('secret')
                    ->info('HMAC secret of the pixel tokens (at least 32 bytes, e.g. "%env(MAIL_KIT_TRACKING_SECRET)%"); null = derived from kernel.secret.')
                    ->defaultNull()
                ->end()
                ->arrayNode('previous_secrets')
                    ->info('Secrets still accepted for verification while rotating tracking.secret.')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                ->end()
                ->scalarNode('retention')
                    ->info('ISO 8601 duration in days ("P90D"): rows older than this are deleted by nowo:mail-kit:tracking:purge, and older tokens are refused.')
                    ->defaultValue('P90D')
                    ->validate()
                        ->ifTrue($days)
                        ->thenInvalid('nowo_mail_kit.tracking.retention must be a duration in days between P1D and P3650D, got %s.')
                    ->end()
                ->end()
                ->integerNode('purge_batch_size')->info('Rows deleted per statement by the purge.')->defaultValue(1000)->min(1)->max(100_000)->end()
                ->scalarNode('connection')->info('DBAL connection of the tracking table (null = default).')->defaultNull()->end()
                ->scalarNode('bus')->info('Messenger bus service id: the pixel only dispatches a RecordMailOpen message (route it to an async transport); null = one synchronous UPDATE.')->defaultNull()->end()
                ->append($listOfStrings('extra_never_track_templates', 'fnmatch patterns (case-insensitive) of template ids never tracked, before the policy is asked, added to the built-in security patterns (which always apply).', []))
                ->integerNode('max_opens_per_send')->info('Opens (human + machine) counted per send at most; later fetches still get the pixel but change nothing.')->defaultValue(1000)->min(1)->max(1_000_000)->end()
                ->booleanNode('skip_redacted')
                    ->info('Never track an e-mail that declares redaction values (MailHeaders::redact(): one-time links and codes).')
                    ->defaultTrue()
                ->end()
                ->integerNode('max_html_bytes')->info('Larger HTML bodies are sent untracked.')->defaultValue(2_097_152)->min(1024)->max(16_777_216)->end()
                ->arrayNode('links')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($listOfStrings('allowed_hosts', 'Hosts whose links may be rewritten: exact, "*.example.com" (sub-domains) or "*" (any). Empty = no link is rewritten.', []))
                        ->append($listOfStrings('allowed_path_prefixes', 'Path prefixes whose links may be rewritten ("/issues" matches /issues and /issues/...); empty = any path of an allowed host.', []))
                        ->append($listOfStrings('credential_query_parameters', 'Extra query / fragment parameter names that mark a credential-bearing link (never rewritten), added to the built-in list.', []))
                        ->append($listOfStrings('credential_path_segments', 'Extra leading words of a path segment that mark a credential-bearing link, added to the built-in list.', []))
                        ->append($listOfStrings('essential_patterns', 'Substrings of the URL or label of links that are tracked but must never be blocked (unsubscribe, preferences, legal): passed as TrackedLink::$essential.', self::ESSENTIAL_LINK_PATTERNS))
                        ->integerNode('max_links')->info('Links rewritten in one e-mail at most.')->defaultValue(100)->min(1)->max(1000)->end()
                    ->end()
                ->end()
                ->arrayNode('machine_opens')
                    ->info('Opens counted apart as machine opens (Apple Mail Privacy Protection, image proxies, scanners). An empty user agent is always a machine.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($listOfStrings('user_agents', 'Case-insensitive user-agent substrings.', self::MACHINE_USER_AGENTS))
                        ->arrayNode('ip_ranges')
                            ->info('Client addresses or CIDR ranges (behind a proxy, configure framework.trusted_proxies).')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue(self::MACHINE_IP_RANGES)
                            ->validate()
                                ->ifTrue(static function (array $v): bool {
                                    foreach ($v as $range) {
                                        if (!self::isIpRange((string) $range)) {
                                            return true;
                                        }
                                    }

                                    return false;
                                })
                                ->thenInvalid('nowo_mail_kit.tracking.machine_opens.ip_ranges must contain IP addresses or CIDR ranges.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? false) === true && (!is_string($v['policy'] ?? null) || $v['policy'] === ''))
                ->thenInvalid('nowo_mail_kit.tracking.enabled needs tracking.policy (your EmailTrackingPolicyInterface service).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? false) === true && !is_string($v['public_base_url'] ?? null))
                ->thenInvalid('nowo_mail_kit.tracking.enabled needs tracking.public_base_url (absolute URL the pixel is served from).')
            ->end();

        return $node;
    }

    /**
     * Seconds of a validated `PnD` duration.
     */
    public static function daysSeconds(string $duration): int
    {
        preg_match('/^P(\d+)D\z/', $duration, $m);

        return (int) ($m[1] ?? 0) * 86_400;
    }

    /**
     * True for an IPv4 / IPv6 address, optionally with a CIDR prefix length in range.
     */
    public static function isIpRange(string $range): bool
    {
        [$address, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $v4               = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if (!$v4 && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }

        return $bits === null || (preg_match('/^\d{1,3}\z/', $bits) === 1 && (int) $bits <= ($v4 ? 32 : 128));
    }

    /**
     * Seconds of a validated `PnD` / `PTnH` / `PnDTnH` duration.
     */
    public static function durationSeconds(string $duration): int
    {
        preg_match('/^P(?:(\d+)D)?(?:T(\d+)H)?\z/', $duration, $m);

        return (int) ($m[1] ?? 0) * 86_400 + (int) ($m[2] ?? 0) * 3600;
    }

    /**
     * Non-empty role strings of a configured list.
     *
     * @return list<string>
     */
    public static function roles(mixed $roles): array
    {
        $list = [];
        foreach (is_array($roles) ? array_values($roles) : [] as $role) {
            if (is_string($role) && trim($role) !== '') {
                $list[] = trim($role);
            }
        }

        return $list;
    }

    /**
     * Lowercase strings of a configured list.
     *
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    public static function lower(array $values): array
    {
        $list = [];
        foreach ($values as $value) {
            $list[] = strtolower(trim((string) $value));
        }

        return $list;
    }
}
