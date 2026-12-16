<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use Nowo\MailKitBundle\Mailbox\Imap\ImapParsedAttachment;

use function array_is_list;
use function count;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_bool;
use function is_string;
use function serialize;
use function unserialize;

/**
 * The child side of {@see IsolatedMimeRunner} (2.12.0) and the format both sides exchange: the child reads the message
 * from one file, runs the library's parse in process and writes the result (plain arrays and strings, serialised; read
 * back without any class) to another file. Run by `bin/mailkit-imap-mime-child.php`.
 *
 * @internal
 */
final class ImapMimeChild
{
    /**
     * Parses `$input` into `$output`; 0 when the result (also "could not read") was written, 1 otherwise.
     */
    public static function main(string $input, string $output): int
    {
        $raw = @file_get_contents($input);
        if (!is_string($raw)) {
            return 1;
        }

        return @file_put_contents($output, self::encode((new InProcessMimeRunner())->run($raw))) === false ? 1 : 0;
    }

    /**
     * The exchanged form of a result (null: the library could not read the message).
     */
    public static function encode(?ImapMimeResult $result): string
    {
        if (!$result instanceof ImapMimeResult) {
            return serialize(null);
        }
        $attachments = [];
        foreach ($result->attachments as $attachment) {
            $attachments[] = [$attachment->filename, $attachment->contentType, $attachment->inline, $attachment->contentId, $attachment->content];
        }

        return serialize([$result->text, $result->html, $attachments]);
    }

    /**
     * A result read back (no object is ever created by the unserialisation).
     *
     * @throws ImapMimeAborted the data is not a result
     */
    public static function decode(string $data): ?ImapMimeResult
    {
        $value = @unserialize($data, ['allowed_classes' => false, 'max_depth' => 4]);
        if ($value === null && $data === serialize(null)) {
            return null;
        }
        if (!is_array($value) || count($value) !== 3 || !array_is_list($value) || !self::optionalString($value[0]) || !self::optionalString($value[1]) || !is_array($value[2])) {
            throw new ImapMimeAborted('The MIME parse answered no result.');
        }
        $attachments = [];
        foreach ($value[2] as $row) {
            if (!is_array($row) || count($row) !== 5 || !array_is_list($row) || !self::optionalString($row[0]) || !is_string($row[1]) || !is_bool($row[2]) || !self::optionalString($row[3]) || !is_string($row[4])) {
                throw new ImapMimeAborted('The MIME parse answered no result.');
            }
            $attachments[] = new ImapParsedAttachment($row[0], $row[1], $row[2], $row[3], $row[4]);
        }

        return new ImapMimeResult($value[0], $value[1], $attachments);
    }

    private static function optionalString(mixed $value): bool
    {
        return $value === null || is_string($value);
    }
}
