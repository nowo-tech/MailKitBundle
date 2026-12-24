<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

use InvalidArgumentException;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomains;

use function array_map;
use function array_values;
use function is_string;
use function preg_match;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/**
 * Options of {@see InternalSenderEvaluator} (2.15.0), built from `graph.inbound.internal_sender`; immutable.
 */
final class InternalSenderOptions
{
    /** @var list<string> lower-cased suffixes, each with its leading dot */
    public readonly array $authSourceSuffixes;

    /** @var list<string> lower-cased AuthMechanism values (2 hex digits) */
    public readonly array $authMechanisms;

    /**
     * @param bool $enabled the feature is on (off: every message is none / disabled)
     * @param bool $requireOriginating require `MessageDirectionality: Originating`
     * @param list<string> $authSourceSuffixes `AuthSource` must end with one of them, on a label boundary (a leading
     *                                         dot is required; at least one)
     * @param list<string> $authMechanisms optional allow-list of `AuthMechanism` values (2 hex digits); empty = any
     *
     * @throws InvalidArgumentException for an empty suffix list, a suffix without its leading dot or not a host name,
     *                                  or a mechanism that is not 2 hex digits
     */
    public function __construct(
        public readonly bool $enabled = false,
        public readonly bool $requireOriginating = true,
        array $authSourceSuffixes = ['.prod.outlook.com'],
        array $authMechanisms = [],
    ) {
        if ($authSourceSuffixes === []) {
            throw new InvalidArgumentException('The internal-sender AuthSource suffix list cannot be empty.');
        }
        $suffixes = [];
        foreach ($authSourceSuffixes as $suffix) {
            $suffix = is_string($suffix) ? strtolower(trim($suffix)) : '';
            if (!str_starts_with($suffix, '.') || AcceptedDomains::normalize(substr($suffix, 1)) !== substr($suffix, 1)) {
                throw new InvalidArgumentException('An internal-sender AuthSource suffix must be a host name with a leading dot, such as ".prod.outlook.com".');
            }
            $suffixes[] = $suffix;
        }
        $mechanisms = array_values(array_map(static fn (mixed $mechanism): string => is_string($mechanism) ? strtolower(trim($mechanism)) : '', $authMechanisms));
        foreach ($mechanisms as $mechanism) {
            if (preg_match('/^[0-9a-f]{2}\z/', $mechanism) !== 1) {
                throw new InvalidArgumentException('An internal-sender AuthMechanism must be 2 hexadecimal digits.');
            }
        }
        $this->authSourceSuffixes = $suffixes;
        $this->authMechanisms     = $mechanisms;
    }
}
