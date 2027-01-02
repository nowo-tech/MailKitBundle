<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use RuntimeException;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function file_get_contents;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function trim;

/**
 * The definition of `mail_kit_mailbox_held` that docs/UPGRADING.md gives to hosts that write their own migration
 * (2.19.0), read from the document, so the tests compare it with what the schema command creates.
 */
final class HeldTableDocumentation
{
    /**
     * The statements of the platform's block, with the prefix on the table and index names.
     *
     * @return list<string>
     */
    public static function statements(AbstractPlatform $platform, string $prefix = ''): array
    {
        $name = match (true) {
            $platform instanceof MariaDBPlatform       => 'MariaDB',
            $platform instanceof AbstractMySQLPlatform => 'MySQL',
            $platform instanceof PostgreSQLPlatform    => 'PostgreSQL',
            default                                    => throw new RuntimeException('No definition is documented for this platform.'),
        };
        $document = (string) file_get_contents(__DIR__ . '/../../docs/UPGRADING.md');
        if (preg_match('/^```sql\n-- mail_kit_mailbox_held, ' . preg_quote($name, '/') . '[^\n]*\n(.*?)^```$/ms', $document, $block) !== 1) {
            throw new RuntimeException('docs/UPGRADING.md has no definition for ' . $name . '.');
        }
        $sql = (string) preg_replace('/\b(idx_mail_kit_mailbox_held_at|mail_kit_mailbox_held)\b/', $prefix . '$1', $block[1]);

        return array_values(array_filter(array_map(trim(...), explode(';', $sql)), static fn (string $statement): bool => $statement !== ''));
    }
}
