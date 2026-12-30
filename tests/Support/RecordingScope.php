<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Support;

use Sentry\Severity;

/**
 * Records what the reporter sets on a Sentry scope (`Scope` on sentry-symfony 5.x, `IsolationScope` on 6.x).
 */
final class RecordingScope
{
    public ?string $level = null;

    /** @var array<string, string> */
    public array $tags = [];

    /** @var array<string, mixed> */
    public array $extra = [];

    public function setLevel(Severity $level): void
    {
        $this->level = (string) $level;
    }

    public function setTag(string $key, string $value): void
    {
        $this->tags[$key] = $value;
    }

    public function setExtra(string $key, mixed $value): void
    {
        $this->extra[$key] = $value;
    }
}
