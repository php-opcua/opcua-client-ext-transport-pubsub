<?php

declare(strict_types=1);

use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\ExtTransportPubSub\Encoding\UadpDataSetMessageCodec;
use PhpOpcua\Client\ExtTransportPubSub\Exception\PubSubDecodeException;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetField;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetMessage;
use PhpOpcua\Client\ExtTransportPubSub\Types\DataSetMetaData;
use PhpOpcua\Client\ExtTransportPubSub\Types\FieldEncoding;
use PhpOpcua\Client\ExtTransportPubSub\Types\FieldMetaData;
use PhpOpcua\Client\Types\BuiltinType;

const RAW_DATA_FLAGS = "\x03";

describe('RawData wire layout (Part 14 §7.2.4.5)', function () {

    it('carries no field count', function () {
        $meta = new DataSetMetaData('raw', [
            new FieldMetaData('a', BuiltinType::Int32),
            new FieldMetaData('b', BuiltinType::Boolean),
        ]);
        $wire = RAW_DATA_FLAGS . pack('V', 7) . "\x01";
        $message = new DataSetMessage(1, FieldEncoding::RawData, [new DataSetField('a', 7), new DataSetField('b', true)]);

        $encoder = new BinaryEncoder();
        (new UadpDataSetMessageCodec())->encode($encoder, $message, $meta);
        expect($encoder->getBuffer())->toBe($wire);

        $decoded = (new UadpDataSetMessageCodec())->decode(new BinaryDecoder($wire), 1, $meta);
        expect(array_map(fn ($field) => [$field->name, $field->value], $decoded->fields))->toBe([['a', 7], ['b', true]]);
    });

    it('reads and writes one-dimensional arrays', function () {
        $meta = new DataSetMetaData('raw', [new FieldMetaData('a', BuiltinType::UInt16, valueRank: 1)]);
        $wire = RAW_DATA_FLAGS . pack('V', 3) . pack('v3', 1, 2, 3);

        $decoded = (new UadpDataSetMessageCodec())->decode(new BinaryDecoder($wire), 1, $meta);
        expect($decoded->fields[0]->value)->toBe([1, 2, 3]);

        $encoder = new BinaryEncoder();
        (new UadpDataSetMessageCodec())->encode($encoder, $decoded, $meta);
        expect($encoder->getBuffer())->toBe($wire);
    });

    it('rejects an array longer than the message', function () {
        $meta = new DataSetMetaData('raw', [new FieldMetaData('a', BuiltinType::Byte, valueRank: 1)]);

        expect(fn () => (new UadpDataSetMessageCodec())->decode(new BinaryDecoder(RAW_DATA_FLAGS . pack('V', 0x7FFFFFFF)), 1, $meta))
            ->toThrow(PubSubDecodeException::class, 'exceeds the message');
    });

    it('rejects matrices instead of returning wrong values', function () {
        $meta = new DataSetMetaData('raw', [new FieldMetaData('a', BuiltinType::Byte, valueRank: 2)]);

        expect(fn () => (new UadpDataSetMessageCodec())->decode(new BinaryDecoder(RAW_DATA_FLAGS . "\0\0\0\0"), 1, $meta))
            ->toThrow(PubSubDecodeException::class, 'dimensions');
    });
});
