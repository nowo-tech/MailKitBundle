<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Tests\Support\HeldTableDocumentation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function explode;
use function implode;
use function preg_match;
use function preg_replace;
use function preg_split;
use function sort;
use function str_starts_with;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * 2.20.0: the definition of `mail_kit_mailbox_held` in docs/UPGRADING.md, which hosts copy into their migration, is the
 * one the schema command creates: names, types, lengths, nulls, collations, key and index.
 */
final class MailboxHeldSchemaTest extends TestCase
{
    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public static function platforms(): iterable
    {
        yield 'MySQL' => [new MySQL80Platform()];
        yield 'MariaDB' => [new MariaDBPlatform()];
        yield 'PostgreSQL' => [new PostgreSQLPlatform()];
    }

    #[DataProvider('platforms')]
    public function testTheDocumentedDefinitionIsTheOneCreated(AbstractPlatform $platform): void
    {
        $store  = new MailboxStore($this->createStub(ManagerRegistry::class));
        $schema = new Schema();
        $store->defineSchema($schema, $platform);

        $created    = $this->definition($platform->getCreateTableSQL($schema->getTable($store->heldTable())));
        $documented = $this->definition(HeldTableDocumentation::statements($platform));
        self::assertCount(9, $documented, 'seven columns, the primary key and one index');
        self::assertSame($created, $documented);
    }

    /**
     * The columns, the key and the index of the statements, whatever their order, quotes and spaces.
     *
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private function definition(array $statements): array
    {
        $parts = [];
        foreach ($statements as $statement) {
            $sql = strtolower(trim((string) preg_replace(['/[`"]/', '/\s+/', '/\s*([(),])\s*/'], ['', ' ', '$1'], $statement)));
            if (preg_match('/^create index (\S+) on mail_kit_mailbox_held(\(.+\))$/', $sql, $index) === 1) {
                $parts[] = 'index ' . $index[1] . $index[2];

                continue;
            }
            self::assertTrue(str_starts_with($sql, 'create table mail_kit_mailbox_held('), $sql);
            $open = (int) strpos($sql, '(');
            // What follows the last parenthesis are the table options of the platform.
            $body = substr($sql, $open + 1, (int) strrpos($sql, ')') - $open - 1);
            foreach ((array) preg_split('/,(?![^(]*\))/', $body) as $part) {
                $part = (string) $part;
                if (preg_match('/^(primary key|index )/', $part) !== 1) {
                    // MySQL takes the attributes of a column in any order.
                    $words = explode(' ', (string) preg_replace('/\)(?=\S)/', ') ', $part));
                    sort($words);
                    $part = implode(' ', $words);
                }
                $parts[] = $part;
            }
        }
        sort($parts);

        return $parts;
    }
}
