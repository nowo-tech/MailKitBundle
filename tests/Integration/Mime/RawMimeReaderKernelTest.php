<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Mime;

use Nowo\MailKitBundle\Mailbox\Mime\RawMimeReaderInterface;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeRejected;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeRejection;
use Nowo\MailKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

use function str_repeat;
use function strlen;

/**
 * 2.14.0 MK-RAW-MIME: the reader is a public service on every host, bounded by `inbound_mime.limits`.
 */
final class RawMimeReaderKernelTest extends KernelTestCase
{
    public function testThePublicServiceReadsWithTheDefaults(): void
    {
        $reader = $this->bootKernel()->getContainer()->get(RawMimeReaderInterface::class);
        self::assertInstanceOf(RawMimeReaderInterface::class, $reader);

        self::assertSame('hello', $reader->read("From: a@example.com\n\nhello")->text);
    }

    public function testTheConfiguredLimitsApply(): void
    {
        $reader = $this->bootKernel(['inbound_mime' => ['limits' => ['max_raw_bytes' => 2048, 'max_text_bytes' => 1024]]])->getContainer()->get(RawMimeReaderInterface::class);
        self::assertInstanceOf(RawMimeReaderInterface::class, $reader);

        try {
            $reader->read("From: a@example.com\n\n" . str_repeat('x', 2048));
            self::fail('Expected too_large.');
        } catch (RawMimeRejected $rejected) {
            self::assertSame(RawMimeRejection::TooLarge, $rejected->reason);
        }
        self::assertSame(1024, strlen($reader->read("From: a@example.com\n\n" . str_repeat('y', 1500))->text));
    }

    public function testOutOfRangeLimitsAreRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->bootKernel(['inbound_mime' => ['limits' => ['max_parts' => 0]]]);
    }
}
