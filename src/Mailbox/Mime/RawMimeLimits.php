<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use InvalidArgumentException;
use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;

/**
 * Bounds of {@see RawMimeReader} (2.14.0, `nowo_mail_kit.inbound_mime.limits`). Every bound is enforced while the
 * message is read, never after a tree was built. Peak memory is about three times the raw size (the input, its
 * LF-normalised copy and the decoded parts, which are never larger than their encoded form).
 */
final readonly class RawMimeLimits
{
    /**
     * @param int $maxRawBytes largest raw message (checked first)
     * @param int $maxParts most MIME entities, multiparts included
     * @param int $maxDepth deepest multipart nesting (the top level is 1)
     * @param int $maxHeaderBytes largest header block, top level or of one part
     * @param int $maxHeaders most fields in one header block (after unfolding)
     * @param int $maxFileBytes largest decoded file; larger ones are not decoded (estimated from the encoded size)
     * @param int $maxTextBytes text (and HTML) body kept, in all; longer bodies are cut, never refused
     * @param int $maxHeaderValueBytes longest header value kept (longer values are cut; `Authentication-Results` is kept
     *                                 up to 16 KB, see {@see AuthenticationResults::MAX_HEADER})
     */
    public function __construct(
        public int $maxRawBytes = 31_457_280,
        public int $maxParts = 100,
        public int $maxDepth = 10,
        public int $maxHeaderBytes = 262_144,
        public int $maxHeaders = 500,
        public int $maxFileBytes = 15_728_640,
        public int $maxTextBytes = 1_048_576,
        public int $maxHeaderValueBytes = 8192,
    ) {
        foreach (['maxRawBytes' => $maxRawBytes, 'maxParts' => $maxParts, 'maxDepth' => $maxDepth, 'maxHeaderBytes' => $maxHeaderBytes, 'maxHeaders' => $maxHeaders, 'maxFileBytes' => $maxFileBytes, 'maxTextBytes' => $maxTextBytes, 'maxHeaderValueBytes' => $maxHeaderValueBytes] as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException('RawMimeLimits::$' . $name . ' must be at least 1.');
            }
        }
    }
}
