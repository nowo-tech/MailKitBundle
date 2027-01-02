<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Closure;
use Nowo\MailKitBundle\TestMail\TestMailComposerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * A host composer for tests (2.19.0): records the arguments and answers what the test wants (default: a small e-mail).
 */
final class HostTestMailComposer implements TestMailComposerInterface
{
    /** @var list<array{channel: string, label: string, from: string, to: string, locale: string|null}> */
    public array $calls = [];

    /**
     * @param (Closure(): Email)|null $answer
     */
    public function __construct(public ?Closure $answer = null)
    {
    }

    public function compose(string $channel, string $transportLabel, Address $from, Address $to, ?string $locale): Email
    {
        $this->calls[] = ['channel' => $channel, 'label' => $transportLabel, 'from' => $from->getAddress(), 'to' => $to->getAddress(), 'locale' => $locale];

        return $this->answer instanceof Closure ? ($this->answer)() : (new Email())->subject('Host subject')->text('Host text');
    }
}
