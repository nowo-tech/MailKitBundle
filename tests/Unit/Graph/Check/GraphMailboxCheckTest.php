<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Check;

use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheck;
use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheckStep;
use PHPUnit\Framework\TestCase;

final class GraphMailboxCheckTest extends TestCase
{
    public function testStepKeepsOnlyShortTokens(): void
    {
        $step = new GraphMailboxCheckStep(GraphMailboxCheckStep::MAILBOX, GraphMailboxCheck::OUTCOME_DENIED, 403, 'Error Access Denied for a@b.c', 'AADSTS1', 'req id with spaces');

        self::assertNull($step->errorCode);
        self::assertSame('AADSTS1', $step->entraCode);
        self::assertNull($step->requestId);
        self::assertFalse($step->isOk());
    }

    public function testCompletedOutcomes(): void
    {
        $ok     = new GraphMailboxCheckStep(GraphMailboxCheckStep::TOKEN, GraphMailboxCheck::OUTCOME_OK);
        $failed = new GraphMailboxCheckStep(GraphMailboxCheckStep::TOKEN, GraphMailboxCheck::OUTCOME_TRANSPORT);
        $box    = new GraphMailboxCheckStep(GraphMailboxCheckStep::MAILBOX, GraphMailboxCheck::OUTCOME_OK);

        // A failed token step hides any mailbox step.
        $check = GraphMailboxCheck::completed('acme', $failed, $box);
        self::assertSame(GraphMailboxCheck::OUTCOME_TRANSPORT, $check->outcome);
        self::assertNull($check->mailbox);
        self::assertSame($failed, $check->failedStep());

        // A token step without a mailbox step is not a success.
        self::assertSame(GraphMailboxCheck::OUTCOME_UNEXPECTED, GraphMailboxCheck::completed('acme', $ok)->outcome);
        self::assertNull(GraphMailboxCheck::completed('acme', $ok)->failedStep());

        self::assertTrue(GraphMailboxCheck::completed('acme', $ok, $box)->isOk());
    }
}
