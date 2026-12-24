<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

/**
 * Reads a raw RFC 5322 / MIME message within bounds (2.14.0, MK-RAW-MIME). The built-in {@see RawMimeReader} is the
 * default (public service `Nowo\MailKitBundle\Mailbox\Mime\RawMimeReaderInterface`); a library-backed reader can
 * replace it behind this port. Implementations are stateless (FrankenPHP worker-safe).
 */
interface RawMimeReaderInterface
{
    /**
     * Headers, first text and HTML bodies and files of a raw message.
     *
     * @throws RawMimeRejected over a limit, or not a message at all
     */
    public function read(string $raw): RawMimeMessage;
}
