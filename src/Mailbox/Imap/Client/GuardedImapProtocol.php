<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Client;

use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\RuntimeException;

use function base64_encode;
use function fgets;
use function hrtime;
use function is_resource;
use function is_string;
use function str_ends_with;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_socket_enable_crypto;
use function strlen;
use function strtoupper;
use function substr;
use function trim;

use const PHP_INT_MAX;
use const STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

/**
 * The library's IMAP protocol with MailKit's safeguards (2.12.0, audit ZLD), one object per connection:
 *
 * - **Deadline**: every read checks an absolute deadline for the whole operation (on top of the per-read timeout), so
 *   a server that drips bytes cannot hold a worker; lines are read in chunks instead of byte by byte.
 * - **STARTTLS**: TLS 1.2 or 1.3; bytes the server sent after its `OK` and before the handshake (response injection)
 *   refuse the connection instead of being read later as if they came over TLS.
 * - **XOAUTH2**: nothing is written to the PHP error log (the library logs server challenges); a `NO` / `BAD` answer
 *   throws {@see ImapServerErrorException} (a refusal), a read failure {@see RuntimeException} (transient).
 *
 * @internal
 */
class GuardedImapProtocol extends ImapProtocol
{
    /** TLS versions accepted after STARTTLS (implicit TLS takes them from the stream context). */
    public const CRYPTO_METHOD = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /** Longest chunk read at once from the socket. */
    private const CHUNK = 65_536;

    /** Most server lines read while authenticating (continuations and untagged lines). */
    private const MAX_AUTH_LINES = 16;

    private int $deadline = PHP_INT_MAX;

    /**
     * Sets the absolute deadline (`hrtime(true)` nanoseconds) of the operation on this connection.
     */
    public function setDeadline(int $deadline): void
    {
        // @igor-ignore - One protocol object per connection (built per call, closed in finally), never shared.
        $this->deadline = $deadline;
    }

    /**
     * {@inheritDoc}
     */
    public function getCryptoMethod(): int
    {
        return self::CRYPTO_METHOD;
    }

    /**
     * {@inheritDoc}
     *
     * Read in chunks, under the operation deadline.
     */
    public function nextLine(Response $response): string
    {
        if (!is_resource($this->stream)) {
            throw new RuntimeException('not connected');
        }
        $line  = '';
        $ended = false;
        do {
            if (hrtime(true) > $this->deadline) {
                throw new RuntimeException('operation deadline exceeded');
            }
            $chunk = fgets($this->stream, self::CHUNK);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $line .= $chunk;
            $ended = str_ends_with($chunk, "\n");
        } while (!$ended);
        if ($line === '') {
            throw new RuntimeException('empty response');
        }
        if (!$ended) {
            $line .= "\n";
        }
        // The library documents an array, and passes each line as a string (as here).
        // @igor-ignore - The response belongs to this one request on a per-call connection, never shared.
        $response->addResponse($line); // @phpstan-ignore argument.type

        return $line;
    }

    /**
     * {@inheritDoc}
     *
     * XOAUTH2 (RFC 7628 framing): a continuation is answered with an empty line (the server then refuses); nothing is
     * logged.
     *
     * @throws ImapServerErrorException the server answered `NO` / `BAD` (its status line, without the request)
     * @throws RuntimeException a read failed, timed out or the deadline passed
     */
    public function authenticate(string $user, string $token): Response
    {
        $tag      = null;
        $response = $this->sendRequest('AUTHENTICATE', ['XOAUTH2', base64_encode("user={$user}\1auth=Bearer {$token}\1\1")], $tag);
        $prefix   = $tag . ' ';
        for ($i = 0; $i < self::MAX_AUTH_LINES; ++$i) {
            $line = $this->nextLine($response);
            if (str_starts_with($line, '+')) {
                $this->write($response, '');

                continue;
            }
            if (!str_starts_with($line, $prefix)) {
                continue;
            }
            $status = trim(substr($line, strlen($prefix)));
            if (str_starts_with(strtoupper($status), 'OK')) {
                // @igor-ignore - The response belongs to this one request on a per-call connection, never shared.
                return $response->setResult([true]);
            }

            throw new ImapServerErrorException($status);
        }

        throw new RuntimeException('authentication did not finish');
    }

    /**
     * {@inheritDoc}
     *
     * Refuses bytes received after the `OK` and before the handshake; TLS 1.2 or 1.3.
     */
    protected function enableStartTls(): void
    {
        $this->requestAndResponse('STARTTLS');
        $stream = $this->stream;
        if (!is_resource($stream) || stream_get_meta_data($stream)['unread_bytes'] !== 0) {
            throw new ConnectionFailedException('unexpected data before the TLS handshake');
        }
        if (@stream_socket_enable_crypto($stream, true, self::CRYPTO_METHOD) !== true) {
            throw new ConnectionFailedException('failed to enable TLS');
        }
    }
}
