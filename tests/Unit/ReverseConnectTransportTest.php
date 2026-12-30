<?php

declare(strict_types=1);

use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\ExtReverseConnect\ReverseConnectListener;
use PhpOpcua\Client\ExtReverseConnect\ReverseConnectTransport;
use PhpOpcua\Client\ExtReverseConnect\ReverseHelloValidator;

const RCT_SERVER = 'urn:trusted:server';

function rctListener(): ReverseConnectListener
{
    $listener = new ReverseConnectListener('127.0.0.1', 0, new ReverseHelloValidator([RCT_SERVER, 'urn:other:server']));
    $listener->listen();

    return $listener;
}

/**
 * Dial the listener as a server would.
 *
 * @return resource
 */
function rctDial(ReverseConnectListener $listener, string $serverUri = RCT_SERVER, ?string $frame = null)
{
    $payload = pack('V', strlen($serverUri)) . $serverUri . pack('V', 13) . 'opc.tcp://h:1';
    $socket = stream_socket_client('tcp://' . $listener->getBindAddress());
    fwrite($socket, $frame ?? 'RHEF' . pack('V', 8 + strlen($payload)) . $payload);
    stream_set_timeout($socket, 1);

    return $socket;
}

describe('ReverseConnectTransport', function () {

    it('uses the accepted connection for discovery and the next one for the session', function () {
        $listener = rctListener();
        $first = rctDial($listener);
        $second = rctDial($listener);
        $transport = new ReverseConnectTransport($listener, RCT_SERVER, $listener->accept(1.0));
        expect($transport->isConnected())->toBeTrue();

        $probe = $transport->createProbe();
        expect($transport->isConnected())->toBeFalse();
        $probe->connect('unreachable.invalid', 1);
        $probe->send('probe');
        $probe->close();
        expect(stream_get_contents($first))->toBe('probe');

        $transport->connect('unreachable.invalid', 1);
        $transport->send('main');
        expect(fread($second, 4))->toBe('main');

        fwrite($second, 'ACKF' . pack('V', 9) . 'x');
        $transport->setReceiveBufferSize(9);
        expect($transport->receive())->toBe('ACKF' . pack('V', 9) . 'x');

        $transport->close();
        $listener->close();
    });

    it('skips other servers, rejected or malformed peers and dead connections', function () {
        $listener = rctListener();
        $ignored = [
            rctDial($listener, 'urn:other:server'),
            rctDial($listener, 'urn:not:allowed'),
            rctDial($listener, frame: str_repeat('x', 16)),
        ];
        fclose(rctDial($listener));
        $good = rctDial($listener);

        $transport = new ReverseConnectTransport($listener, RCT_SERVER, acceptTimeout: 2.0);
        $transport->connect('h', 1);
        $transport->send('hello');

        expect(fread($good, 5))->toBe('hello');
        expect(array_map(stream_get_contents(...), $ignored))->toBe(['', '', '']);

        $transport->close();
        $listener->close();
    });

    it('raises ConnectionException when the server does not connect in time', function () {
        $listener = rctListener();
        $transport = new ReverseConnectTransport($listener, RCT_SERVER, acceptTimeout: 0.02);

        expect(fn () => $transport->connect('h', 1))->toThrow(ConnectionException::class, 'No reverse connection from ' . RCT_SERVER);
        expect(fn () => $transport->send('x'))->toThrow(ConnectionException::class, 'Not connected');
        expect(fn () => $transport->receive())->toThrow(ConnectionException::class, 'Not connected');
        expect($transport->isSecureChannelExternal())->toBeFalse();

        $listener->close();
        expect(fn () => $transport->connect('h', 1))->toThrow(ConnectionException::class, 'not started');
    });
});
