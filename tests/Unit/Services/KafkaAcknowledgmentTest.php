<?php

namespace Tests\Unit\Services;

use App\DataExchange\Kafka\KafkaConsumer;
use App\DataExchange\Exceptions\StreamingServiceException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class KafkaAcknowledgmentTest extends TestCase
{
    public function test_commits_the_specific_message_synchronously(): void
    {
        $inner = new class {
            public $committed;
            public function commit($message): void { $this->committed = $message; }
        };
        $consumer = $this->consumer($inner);
        $message = (object) ['offset' => 45];
        $consumer->acknowledge($message);
        $this->assertSame($message, $inner->committed);
    }

    public function test_commit_errors_escape_the_legacy_consumer_exception_handler(): void
    {
        $inner = new class {
            public function commit($message): void { throw new StreamingServiceException('Broker error'); }
        };
        try {
            $this->consumer($inner)->acknowledge((object) ['offset' => 45]);
            $this->fail('Expected fatal acknowledgment failure');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(StreamingServiceException::class, $e);
            $this->assertInstanceOf(StreamingServiceException::class, $e->getPrevious());
        }
    }

    private function consumer($inner): KafkaConsumer
    {
        // Test the adapter without a native extension or any broker connection.
        return new class($inner) extends KafkaConsumer {
            public function __construct($inner) { $this->kafkaConsumer = $inner; }
        };
    }
}
