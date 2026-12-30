<?php

declare(strict_types=1);

use PhpOpcua\Client\ExtTransportPubSub\Encoding\UadpNetworkMessageCodec;
use PhpOpcua\Client\ExtTransportPubSub\Event\SecurityValidationFailed;
use PhpOpcua\Client\ExtTransportPubSub\Exception\PubSubSecurityException;
use PhpOpcua\Client\ExtTransportPubSub\Security\PubSubSecurityCodec;
use PhpOpcua\Client\ExtTransportPubSub\Security\PubSubSecurityMode;
use PhpOpcua\Client\ExtTransportPubSub\Security\PubSubSecurityOptions;
use PhpOpcua\Client\ExtTransportPubSub\Security\StaticGroupKeyProvider;
use PhpOpcua\Client\ExtTransportPubSub\SubscriberBuilder;
use PhpOpcua\Client\ExtTransportPubSub\Tests\Unit\Kernel\CollectingDispatcher;
use PhpOpcua\Client\ExtTransportPubSub\Tests\Unit\Kernel\FakeTransport;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetField;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetMessage;
use PhpOpcua\Client\ExtTransportPubSub\Types\FieldEncoding;
use PhpOpcua\Client\ExtTransportPubSub\Types\NetworkMessage;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\Variant;

function enforcementCodec(PubSubSecurityMode $mode): UadpNetworkMessageCodec
{
    return new UadpNetworkMessageCodec(security: enforcementOptions($mode));
}

function enforcementOptions(PubSubSecurityMode $mode): PubSubSecurityOptions
{
    return new PubSubSecurityOptions(
        $mode,
        new StaticGroupKeyProvider(str_repeat('s', 32), str_repeat('e', 32), 'nnnn'),
    );
}

function enforcementMessage(): NetworkMessage
{
    return new NetworkMessage(100, 1, 0, 0, null, [
        new DataSetMessage(7, FieldEncoding::Variant, [new DataSetField('v', new Variant(BuiltinType::Int32, 42))]),
    ]);
}

describe('Message security enforcement', function () {

    it('rejects a message with less security than configured', function (PubSubSecurityMode $required, PubSubSecurityMode $sent) {
        $payload = enforcementCodec($sent)->encode(enforcementMessage());

        expect(fn () => enforcementCodec($required)->decode($payload, []))->toThrow(PubSubSecurityException::class);
    })->with([
        'plain message, Sign required' => [PubSubSecurityMode::Sign, PubSubSecurityMode::None],
        'plain message, SignAndEncrypt required' => [PubSubSecurityMode::SignAndEncrypt, PubSubSecurityMode::None],
        'signed message, SignAndEncrypt required' => [PubSubSecurityMode::SignAndEncrypt, PubSubSecurityMode::Sign],
    ]);

    it('accepts a message with at least the configured security', function (PubSubSecurityMode $required, PubSubSecurityMode $sent) {
        $payload = enforcementCodec($sent)->encode(enforcementMessage());

        expect(enforcementCodec($required)->decode($payload, [])->dataSetMessages[0]->fields[0]->value->value)->toBe(42);
    })->with([
        [PubSubSecurityMode::Sign, PubSubSecurityMode::Sign],
        [PubSubSecurityMode::Sign, PubSubSecurityMode::SignAndEncrypt],
        [PubSubSecurityMode::SignAndEncrypt, PubSubSecurityMode::SignAndEncrypt],
    ]);

    it('rejects a secured message whose header does not declare a signature', function () {
        $payload = enforcementCodec(PubSubSecurityMode::Sign)->encode(enforcementMessage());
        $securityFlagsOffset = 9;
        expect($payload[$securityFlagsOffset])->toBe("\x01");
        $payload[$securityFlagsOffset] = "\x00";

        expect(fn () => enforcementCodec(PubSubSecurityMode::Sign)->decode($payload, []))
            ->toThrow(PubSubSecurityException::class, 'not signed');
    });

    it('does not deliver an injected plain message to a secured subscriber', function () {
        $transport = new FakeTransport();
        $transport->enqueue((new UadpNetworkMessageCodec())->encode(enforcementMessage()));
        $dispatcher = new CollectingDispatcher();

        $subscriber = SubscriberBuilder::create()
            ->setEventDispatcher($dispatcher)
            ->listenOn([$transport], [], enforcementOptions(PubSubSecurityMode::Sign));

        expect($subscriber->poll(5))->toBe([]);
        expect($dispatcher->of(SecurityValidationFailed::class))->toHaveCount(1);
    });

    it('refuses security options that the codec would ignore', function () {
        expect(fn () => SubscriberBuilder::create()->useJson()->listenOn(
            [new FakeTransport()],
            [],
            enforcementOptions(PubSubSecurityMode::Sign),
        ))->toThrow(PubSubSecurityException::class, 'useJson()');
    });

    it('still builds a JSON subscriber when no security is requested', function () {
        $subscriber = SubscriberBuilder::create()->useJson()->listenOn(
            [new FakeTransport()],
            [],
            new PubSubSecurityOptions(PubSubSecurityMode::None),
        );

        expect($subscriber->isRunning())->toBeFalse();
    });

    it('refuses an empty signing key', function () {
        expect(fn () => new StaticGroupKeyProvider('', '', 'nnnn'))->toThrow(PubSubSecurityException::class, 'empty');
        expect(fn () => PubSubSecurityCodec::verify('x', str_repeat("\0", 32), ''))->toThrow(PubSubSecurityException::class, 'empty');
    });

    it('starts the AES-CTR block counter at 1 (Part 14, Table "Layout of the counter block")', function () {
        $key = str_repeat("\x02", 32);
        $counterBlocks = 'nnnn' . 'mmmmmmmm' . "\x00\x00\x00\x01" . 'nnnn' . 'mmmmmmmm' . "\x00\x00\x00\x02";
        $keystream = openssl_encrypt($counterBlocks, 'aes-256-ecb', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);

        expect(PubSubSecurityCodec::encryptCtr(str_repeat("\0", 32), 'nnnn', 'mmmmmmmm', $key))->toBe($keystream);
    });
});
