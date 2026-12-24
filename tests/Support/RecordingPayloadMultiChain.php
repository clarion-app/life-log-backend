<?php

namespace Tests\Support;

/**
 * Recording stand-in for the MultiChain service, as far as the bridge uses
 * one, that keeps what was published: chainUpdate() asks liststreams()
 * whether the model's stream exists (getModelStream() -> createStream()) and
 * then publishes the row. Nothing else is answered; a call the bridge makes
 * beyond these two is an error, so a change in what the bridge asks of the
 * chain shows up in the pins. (RecordingMultiChain, used by the existing
 * tests, keeps only the stream and key.)
 */
final class RecordingPayloadMultiChain
{
    /**
     * Every publication, in the order the bridge made them.
     *
     * @var list<array{stream: string, key: string, entry: array|null, raw: string}>
     */
    public array $published = [];

    public function publish($stream, $key, $value)
    {
        $json = @hex2bin((string) $value);
        $entry = $json === false ? null : json_decode($json, true);

        $this->published[] = [
            'stream' => (string) $stream,
            'key' => (string) $key,
            'entry' => is_array($entry) ? $entry : null,
            'raw' => $json === false ? (string) $value : $json,
        ];

        return 'test-txid';
    }

    /** The stream already exists. */
    public function liststreams($stream)
    {
        return [['name' => $stream]];
    }

    /** Hand back what was published since the last call, and forget it. */
    public function take(): array
    {
        $published = $this->published;
        $this->published = [];

        return $published;
    }
}
