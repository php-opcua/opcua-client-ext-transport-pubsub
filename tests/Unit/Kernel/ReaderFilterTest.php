<?php

declare(strict_types=1);

use PhpOpcua\Client\ExtTransportPubSub\Encoding\JsonNetworkMessageCodec;
use PhpOpcua\Client\ExtTransportPubSub\Encoding\UadpNetworkMessageCodec;
use PhpOpcua\Client\ExtTransportPubSub\Event\TransportError;
use PhpOpcua\Client\ExtTransportPubSub\Exception\PubSubDecodeException;
use PhpOpcua\Client\ExtTransportPubSub\Exception\UnsupportedTransportException;
use PhpOpcua\Client\ExtTransportPubSub\SubscriberBuilder;
use PhpOpcua\Client\ExtTransportPubSub\Tests\Unit\Kernel\CollectingDispatcher;
use PhpOpcua\Client\ExtTransportPubSub\Tests\Unit\Kernel\FakeTransport;
use PhpOpcua\Client\ExtTransportPubSub\Transport\PubSubTransportInterface;
use PhpOpcua\Client\ExtTransportPubSub\Transport\ReceivedPayload;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetField;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetMessage;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetMetaData;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetReaderConfig;
use PhpOpcua\Client\ExtTransportPubSub\Types\FieldEncoding;
use PhpOpcua\Client\ExtTransportPubSub\Types\FieldMetaData;
use PhpOpcua\Client\ExtTransportPubSub\Types\NetworkMessage;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\Variant;

function filterMessage(int|string $publisherId, int $groupId, int ...$writerIds): NetworkMessage
{
    return new NetworkMessage($publisherId, $groupId, 0, 0, null, array_map(
        fn (int $id) => new DataSetMessage($id, FieldEncoding::Variant, [new DataSetField('v', new Variant(BuiltinType::Int32, $id))]),
        array_values($writerIds),
    ));
}

function filterReader(int|string $publisherId, int $groupId, int $writerId): DataSetReaderConfig
{
    return new DataSetReaderConfig($publisherId, $groupId, $writerId, new DataSetMetaData('m', [new FieldMetaData('v', BuiltinType::Int32)]));
}

/**
 * @param list<DataSetReaderConfig> $readers
 * @return list<int> Writer ids delivered to the subscriber.
 */
function filterDelivered(string $payload, array $readers, bool $json = false): array
{
    $transport = new FakeTransport();
    $transport->enqueue($payload);
    $builder = SubscriberBuilder::create();
    if ($json) {
        $builder->useJson();
    }

    return array_map(fn (DataSetMessage $m) => $m->dataSetWriterId, $builder->listenOn([$transport], $readers)->poll(5));
}

function brokenTransport(bool $open): PubSubTransportInterface
{
    return new class($open) implements PubSubTransportInterface {
        public function __construct(private readonly bool $open)
        {
        }

        public function open(): void
        {
            throw new UnsupportedTransportException('down');
        }

        public function close(): void
        {
        }

        public function poll(int $timeoutMs): ?ReceivedPayload
        {
            throw new UnsupportedTransportException('broken');
        }

        public function isOpen(): bool
        {
            return $this->open;
        }

        public function transportUri(): string
        {
            return 'fake://broken';
        }
    };
}

describe('Reader filtering', function () {

    it('delivers only the DataSetMessages that match a reader', function (bool $json) {
        $codec = $json ? new JsonNetworkMessageCodec() : new UadpNetworkMessageCodec();
        $payload = $codec->encode(filterMessage(100, 1, 7, 8, 9));

        expect(filterDelivered($payload, [filterReader(100, 1, 8)], $json))->toBe([8]);
        expect(filterDelivered($payload, [filterReader(100, 0, 9)], $json))->toBe([9]);
        expect(filterDelivered($payload, [filterReader(100, 2, 8)], $json))->toBe([]);
        expect(filterDelivered($payload, [filterReader(101, 1, 8)], $json))->toBe([]);
        expect(filterDelivered($payload, [], $json))->toBe([7, 8, 9]);
    })->with(['UADP' => false, 'JSON' => true]);

    it('matches any reader group when the message does not declare one', function () {
        $payload = (new JsonNetworkMessageCodec())->encode(filterMessage('press', 0, 7));

        expect(filterDelivered($payload, [filterReader('press', 3, 7)], true))->toBe([7]);
    });

    it('is not disturbed by an undecodable DataSetMessage of another writer', function () {
        $payload = (new UadpNetworkMessageCodec())->encode(filterMessage(100, 1, 7, 8));
        $firstDataSet = strlen($payload) - 2 * 8;
        expect($payload[$firstDataSet])->toBe("\x01");
        $payload[$firstDataSet] = "\x00";

        expect(filterDelivered($payload, [filterReader(100, 1, 8)]))->toBe([8]);
    });
});

describe('JSON input validation', function () {

    it('keeps numeric-looking publisher ids apart', function () {
        $codec = new JsonNetworkMessageCodec();
        $decode = fn (string $id) => $codec->decode('{"MessageType":"ua-data","PublisherId":' . $id . ',"Messages":[]}', [])->publisherId;

        expect($decode('"7"'))->toBe(7);
        expect($decode('"007"'))->toBe('007');
        expect($decode('"99999999999999999999"'))->toBe('99999999999999999999');
        expect(fn () => $decode('[1]'))->toThrow(PubSubDecodeException::class, 'PublisherId');
    });

    it('accepts a null value and rejects a malformed type', function () {
        $codec = new JsonNetworkMessageCodec();
        $decode = fn (string $field) => $codec->decode('{"MessageType":"ua-data","Messages":[{"DataSetWriterId":1,"Payload":{"v":' . $field . '}}]}', []);

        expect($decode('{"Type":12,"Body":null}')->dataSetMessages[0]->fields[0]->value->value)->toBeNull();
        expect(fn () => $decode('{"Type":[1],"Body":1}'))->toThrow(PubSubDecodeException::class);
    });
});

describe('Transports that fail', function () {

    it('makes run() throw when no transport can be opened', function () {
        $transport = brokenTransport(open: false);
        $dispatcher = new CollectingDispatcher();
        $subscriber = SubscriberBuilder::create()->setEventDispatcher($dispatcher)->listenOn([$transport], []);

        expect(fn () => $subscriber->run())->toThrow(UnsupportedTransportException::class, 'down');
        expect($subscriber->isRunning())->toBeFalse();
        expect($dispatcher->of(TransportError::class))->toHaveCount(1);
    });

    it('waits instead of spinning when no transport is open or polling fails', function (bool $open) {
        $transport = brokenTransport($open);
        $start = hrtime(true);
        SubscriberBuilder::create()->listenOn([$transport], [])->poll(20);

        expect((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(19.0);
    })->with(['closed' => false, 'broken' => true]);
});
