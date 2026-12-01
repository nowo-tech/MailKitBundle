<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Service\MailboxWriterPersonalDataInterface;

use function mb_check_encoding;
use function mb_strlen;
use function preg_match;
use function trim;

/**
 * Who wrote a delegated-mailbox message on the mailbox owner's behalf (2.11.0, D-20261129-15): the host user id and the
 * display name of the writer (a team member replying from a shared mailbox through the owner's connection).
 *
 * The From stays the mailbox: MailKit never sends the writer as `From` or `Sender`. It is part of the message
 * fingerprint, recorded with the send (GDPR: {@see MailboxWriterPersonalDataInterface}),
 * passed to the host's signature hook, optionally written as the header `mailboxes.send.on_behalf_header` (display name
 * only) and returned on the sent copy (`SyncedMessage::$onBehalfOf`).
 *
 * Plain PHP value object (no Doctrine, Symfony or HTTP types).
 */
final readonly class OnBehalfOf
{
    /** Longest host user id. */
    public const MAX_ID = 128;

    /** Longest display name, in characters. */
    public const MAX_NAME = 120;

    /**
     * @param string $id host user id: 1 to 128 characters, UTF-8, no control characters, no surrounding white space
     * @param string $name display name: 1 to 120 characters, UTF-8, no control characters (CR / LF included), no
     *                     surrounding white space
     *
     * @throws InvalidArgumentException on any rule above
     */
    public function __construct(
        public string $id,
        public string $name,
    ) {
        self::check($id, self::MAX_ID, 'id');
        self::check($name, self::MAX_NAME, 'name');
    }

    /**
     * A host user id as accepted here (the GDPR port checks the id it is given the same way).
     *
     * @throws InvalidArgumentException
     */
    public static function validId(string $id): string
    {
        self::check($id, self::MAX_ID, 'id');

        return $id;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function check(string $value, int $max, string $what): void
    {
        if ($value === '' || trim($value) !== $value || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('The writer ' . $what . ' must be 1 to ' . $max . ' characters of UTF-8 without control characters or surrounding white space.');
        }
    }
}
