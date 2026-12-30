<?php

declare(strict_types=1);

namespace PhpOpcua\Client\ExtReverseConnect;

use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\ExtReverseConnect\Exception\ReverseConnectException;
use PhpOpcua\Client\ExtReverseConnect\Exception\ReverseConnectRejectedException;
use PhpOpcua\Client\ExtReverseConnect\Exception\ReverseHelloParseException;
use PhpOpcua\Client\Transport\ClientTransportInterface;
use PhpOpcua\Client\Transport\TcpTransport;
use SensitiveParameter;

/**
 * Transport that never dials out: every connection it uses is opened by the server.
 *
 * The client needs more than one connection: discovery uses the first and
 * closes it, the session uses the next, and each reconnection one more. When
 * a new one is needed this transport waits for the server to announce itself
 * again on the listener, as OPC UA servers do periodically.
 *
 * @see https://reference.opcfoundation.org/Core/Part6/v105/docs/7.1.2.3
 */
final class ReverseConnectTransport implements ClientTransportInterface
{
    public const DEFAULT_ACCEPT_TIMEOUT = 30.0;

    private ?TcpTransport $connection = null;

    /**
     * @param ReverseConnectListener $listener Started listener the server dials.
     * @param string $serverUri Only connections announced by this server are used.
     * @param ?ReverseConnectSession $session Connection already accepted, used first.
     * @param null|float $readTimeout `null` uses {@see TcpTransport::DEFAULT_TIMEOUT}.
     * @param float $acceptTimeout Seconds to wait for the server to connect again.
     *
     * @throws ConnectionException If the socket of the session is not open.
     */
    public function __construct(
        private readonly ReverseConnectListener $listener,
        private readonly string $serverUri,
        ?ReverseConnectSession $session = null,
        private readonly ?float $readTimeout = null,
        private readonly float $acceptTimeout = self::DEFAULT_ACCEPT_TIMEOUT,
    ) {
        if ($session !== null) {
            $this->connection = TcpTransport::fromConnectedSocket($session->socket, $readTimeout);
        }
    }

    /**
     * Wait for the server to connect, unless a connection is already available.
     *
     * Connections from other servers, malformed announcements and connections the server
     * already gave up on are closed and ignored.
     *
     * @param string $host Ignored, the server chooses where it connects from.
     * @param int $port Ignored.
     * @param null|float $timeout Ignored, see the `acceptTimeout` constructor argument.
     * @return void
     *
     * @throws ConnectionException If the server does not connect in time.
     */
    public function connect(string $host, int $port, null|float $timeout = null): void
    {
        if ($this->connection !== null) {
            return;
        }

        $deadline = microtime(true) + $this->acceptTimeout;

        do {
            try {
                $session = $this->listener->accept(max(0.0, $deadline - microtime(true)));
            } catch (ReverseConnectRejectedException|ReverseHelloParseException) {
                continue;
            } catch (ReverseConnectException $e) {
                throw new ConnectionException("No reverse connection from {$this->serverUri}: {$e->getMessage()}", 0, $e);
            }

            if ($session->serverUri === $this->serverUri && ! self::isClosedByPeer($session->socket)) {
                $this->connection = TcpTransport::fromConnectedSocket($session->socket, $this->readTimeout);

                return;
            }

            fclose($session->socket);
        } while (microtime(true) < $deadline);

        throw new ConnectionException("No reverse connection from {$this->serverUri} within {$this->acceptTimeout}s");
    }

    /**
     * @param string $data
     * @return void
     */
    public function send(#[SensitiveParameter] string $data): void
    {
        $this->requireConnection()->send($data);
    }

    /**
     * @return string
     */
    public function receive(): string
    {
        return $this->requireConnection()->receive();
    }

    /**
     * @param int $size
     * @return void
     */
    public function setReceiveBufferSize(int $size): void
    {
        $this->connection?->setReceiveBufferSize($size);
    }

    /**
     * @return void
     */
    public function close(): void
    {
        $this->connection?->close();
        $this->connection = null;
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->connection !== null;
    }

    /**
     * Hand the current connection to the probe, which consumes it. The main transport then waits for the next one.
     *
     * @return self
     */
    public function createProbe(): self
    {
        $probe = new self($this->listener, $this->serverUri, null, $this->readTimeout, $this->acceptTimeout);
        $probe->connection = $this->connection;
        $this->connection = null;

        return $probe;
    }

    /**
     * @return bool
     */
    public function isSecureChannelExternal(): bool
    {
        return false;
    }

    /**
     * The client speaks first after a ReverseHello: a readable socket means the server closed it.
     *
     * @param resource $socket
     * @return bool
     */
    private static function isClosedByPeer(mixed $socket): bool
    {
        $read = [$socket];
        $write = null;
        $except = null;

        return @stream_select($read, $write, $except, 0) !== 0;
    }

    /**
     * @return TcpTransport
     *
     * @throws ConnectionException If the transport is closed.
     */
    private function requireConnection(): TcpTransport
    {
        return $this->connection ?? throw new ConnectionException('Not connected');
    }
}
