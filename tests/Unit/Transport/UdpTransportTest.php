<?php

declare(strict_types=1);

use PhpOpcua\Client\ExtTransportPubSub\Exception\UnsupportedTransportException;
use PhpOpcua\Client\ExtTransportPubSub\Transport\UdpOptions;
use PhpOpcua\Client\ExtTransportPubSub\Transport\UdpTransport;

function pickFreePort(): int
{
    $socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    socket_bind($socket, '127.0.0.1', 0);
    socket_getsockname($socket, $addr, $port);
    socket_close($socket);

    return $port;
}

function loopbackInterfaceName(): string
{
    foreach (net_get_interfaces() as $name => $interface) {
        if (in_array('127.0.0.1', array_column($interface['unicast'] ?? [], 'address'), true)) {
            return (string) $name;
        }
    }

    throw new RuntimeException('No loopback interface');
}

describe('UdpTransport — endpoint parsing', function () {

    it('rejects an endpoint missing port', function () {
        expect(fn () => new UdpTransport('opc.udp://127.0.0.1'))
            ->toThrow(UnsupportedTransportException::class, 'invalid endpoint');
    });

    it('accepts opc.udp:// scheme', function () {
        $transport = new UdpTransport('opc.udp://127.0.0.1:4840');
        expect($transport->transportUri())->toBe('opc.udp://127.0.0.1:4840');
    });
});

describe('UdpTransport — unicast loopback round-trip', function () {
    if (! function_exists('socket_create')) {
        test()->skip('ext-sockets not available');

        return;
    }

    it('opens, receives a unicast datagram, and closes cleanly', function () {
        $port = pickFreePort();
        $transport = new UdpTransport(
            "opc.udp://127.0.0.1:{$port}",
            new UdpOptions(interface: '127.0.0.1'),
        );

        $transport->open();
        try {
            expect($transport->isOpen())->toBeTrue();

            $sender = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            socket_sendto($sender, 'hello-pubsub', 12, 0, '127.0.0.1', $port);
            socket_close($sender);

            $payload = $transport->poll(timeoutMs: 500);
            expect($payload)->not->toBeNull();
            expect($payload->data)->toBe('hello-pubsub');
            expect($payload->sourceUri)->toBe("opc.udp://127.0.0.1:{$port}");
        } finally {
            $transport->close();
        }

        expect($transport->isOpen())->toBeFalse();
    });

    it('poll() returns null when no datagram arrives within the timeout', function () {
        $port = pickFreePort();
        $transport = new UdpTransport(
            "opc.udp://127.0.0.1:{$port}",
            new UdpOptions(interface: '127.0.0.1'),
        );

        $transport->open();
        try {
            expect($transport->poll(timeoutMs: 20))->toBeNull();
        } finally {
            $transport->close();
        }
    });

    it('throws when poll() is called before open()', function () {
        $transport = new UdpTransport('opc.udp://127.0.0.1:1');

        expect(fn () => $transport->poll(0))
            ->toThrow(UnsupportedTransportException::class, 'before open()');
    });

    it('close() is idempotent', function () {
        $port = pickFreePort();
        $transport = new UdpTransport(
            "opc.udp://127.0.0.1:{$port}",
            new UdpOptions(interface: '127.0.0.1'),
        );
        $transport->open();
        $transport->close();
        $transport->close();

        expect($transport->isOpen())->toBeFalse();
    });
});

describe('UdpTransport — multicast interface', function () {

    it('receives a group joined on the interface that has the configured address', function () {
        if (PHP_OS_FAMILY !== 'Linux') {
            test()->markTestSkipped('Loopback multicast routing is only predictable on Linux');
        }

        $port = pickFreePort();
        $transport = new UdpTransport("opc.udp://239.255.77.77:{$port}", new UdpOptions(interface: '127.0.0.1'));
        $transport->open();
        try {
            $sender = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            socket_set_option($sender, IPPROTO_IP, IP_MULTICAST_IF, loopbackInterfaceName());
            socket_sendto($sender, 'multicast', 9, 0, '239.255.77.77', $port);
            socket_close($sender);

            expect($transport->poll(500)?->data)->toBe('multicast');
        } finally {
            $transport->close();
        }
    });

    it('fails clearly when no interface has the configured address', function () {
        $transport = new UdpTransport('opc.udp://239.255.77.77:4840', new UdpOptions(interface: '192.0.2.1'));

        expect(fn () => $transport->open())->toThrow(UnsupportedTransportException::class, 'no local interface');
        expect($transport->isOpen())->toBeFalse();
    });
});
