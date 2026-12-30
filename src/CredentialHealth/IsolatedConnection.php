<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use PDO;

use function in_array;
use function is_a;
use function is_array;
use function is_string;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * 2.16.0 (credential health; audits ZRB-H1 / ZRC-H1 / ZRD-L1 / ZRF-M1 / ZRF-L2 of SlackKit and AuthKit): the
 * connection of its own an outcome write goes through, opened for one recorded token request and closed after it, so a
 * health write never joins the host's transaction or session nor holds a row lock until the host commits.
 *
 * - Opened from the parameters of the health connection with persistence removed (`persistent`, PDO's
 *   `ATTR_PERSISTENT`, a mysqli `p:` host): a persistent connection would hand back the host's own session.
 * - A primary / replica connection becomes a plain connection to the primary (2.17.0, audit ZRI-L4): the row is read
 *   where it is written, never on a lagging replica. The parameters come from DBAL's `Connection::getParams()` (marked `@internal` by
 *   DBAL, public in 3.8 and 4; pinned by a test).
 * - Always in auto-commit mode ({@see Connection::setAutoCommit()} on the connection itself), also when the host's
 *   Configuration turns auto-commit off; the shared Configuration is untouched.
 * - When the host connection is connected, the new session's id must differ from the host's; a match is read a second
 *   time before it counts, and then the connection is refused (closed). The ids are read on the native connections
 *   ({@see ServerSession}, 2.17.1), never through the host's DBAL connection. Nothing to compare (the host connection is
 *   not open or is on a replica, an id cannot be read): refused when a transaction is already open in the session. Behind PgBouncer in transaction pooling, ProxySQL or a primary / replica
 *   connection two sessions can report the same id by coincidence: the check is a guard, not a proof.
 * - None for an in-memory SQLite database or a wrapped PDO (no second session can reach it / it is the same session).
 *
 * Stateless (static methods only; the connection belongs to the caller, who closes it).
 *
 * @internal
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class IsolatedConnection
{
    /**
     * A connection of its own, ready for the outcome writes; null when there can be none (in-memory SQLite, a wrapped
     * PDO) or when it turned out to be, or could be, the host's session (closed again).
     *
     * @param (Closure(Connection): ?string)|null $sessionId server session id of a connection (tests; default
     *                                                       {@see self::sessionId()})
     */
    public static function open(Connection $shared, ?Closure $sessionId = null): ?Connection
    {
        $params = self::params($shared->getParams());
        if ($params === null) {
            return null;
        }
        $isolated = DriverManager::getConnection($params, $shared->getConfiguration()); // @phpstan-ignore argument.type
        // Each write commits on its own, whatever the host's auto_commit (audit ZRF-M1).
        // @igor-ignore - Connection created here, before its first use, and closed by the caller after the writes.
        $isolated->setAutoCommit(true);
        // Opened here, outside any swallowed read: a failure to connect is the caller's to log.
        $isolated->getNativeConnection();
        $separate = self::separate($shared, $isolated, $sessionId);
        if ($separate === false || ($separate === null && ServerSession::transactionOpen($isolated) === true)) {
            $isolated->close();

            return null;
        }

        return $isolated;
    }

    /**
     * The parameters of a second session: the same server and credentials, never persistent; null for an in-memory
     * SQLite database or a wrapped PDO.
     *
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>|null
     */
    public static function params(array $params): ?array
    {
        if (isset($params['pdo']) || ($params['memory'] ?? false) === true || in_array($params['path'] ?? null, [':memory:', ''], true)) {
            return null;
        }
        if (is_array($params['primary'] ?? null)) {
            // Audit ZRI-L4: a plain connection to the primary, never a replica (a read there could miss a transition
            // under lag): the primary's parameters over the shared ones, without the replicas and the wrapper class.
            $primary = $params['primary'];
            unset($params['primary'], $params['replica'], $params['keepReplica']);
            if (is_string($params['wrapperClass'] ?? null) && is_a($params['wrapperClass'], PrimaryReadReplicaConnection::class, true)) {
                unset($params['wrapperClass']);
            }
            $params = $primary + $params;
        }

        return self::withoutPersistence($params);
    }

    /**
     * Whether the isolated connection is another server session than the host's: null (not checked) when the host
     * connection is not connected (never opened for the check) or is on a replica (another server's ids), or when an id
     * cannot be read; false when both use one native connection (nothing is sent) or when the ids match, also in a second
     * read of both (audit ZRF-L2).
     *
     * @param (Closure(Connection): ?string)|null $sessionId default {@see self::sessionId()}
     */
    public static function separate(Connection $shared, Connection $isolated, ?Closure $sessionId = null): ?bool
    {
        if (!($shared instanceof PrimaryReadReplicaConnection ? $shared->isConnectedToPrimary() : $shared->isConnected())) {
            return null;
        }
        if (ServerSession::same($shared, $isolated)) {
            return false;
        }
        $sessionId ??= self::sessionId(...);
        $host = $sessionId($shared);
        $own  = $host !== null ? $sessionId($isolated) : null;
        if ($host === null || $own === null) {
            return null;
        }

        return $own !== $host || $sessionId($shared) !== $sessionId($isolated);
    }

    /**
     * The server session id of an open connection, read on its native connection ({@see ServerSession::id()}); null for
     * other platforms or when it cannot be read.
     */
    public static function sessionId(Connection $connection): ?string
    {
        return ServerSession::id($connection);
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    private static function withoutPersistence(array $params): array
    {
        $params['persistent'] = false;
        if (is_array($params['driverOptions'] ?? null)) {
            unset($params['driverOptions'][PDO::ATTR_PERSISTENT]);
        }
        if (is_string($params['host'] ?? null) && str_starts_with(strtolower($params['host']), 'p:')) {
            $params['host'] = substr($params['host'], 2);
        }

        return $params;
    }
}
