<?php

use Goldnead\LeadMagnets\Events\SeriesRequested;
use Goldnead\LeadMagnets\Integrations\AutomationsBridge;
use Goldnead\LeadMagnets\Integrations\SiblingBridges;
use Goldnead\LeadMagnets\Tests\Fixtures\SiblingStubs;
use Illuminate\Support\Facades\Facade;

/*
 * The provider boots the sibling bridges in two passes, because a sibling may
 * register after the first one. The series trigger has to survive that order:
 * a missing trigger throws nothing, the mail series simply never starts.
 */

class BootOrderAutomations
{
    /** @var list<string> */
    public array $registered = [];

    public function registerEventTrigger(string $eventClass, array $definition): self
    {
        $this->registered[] = $eventClass.' '.$definition['handle'];

        return $this;
    }
}

class BootOrderAutomationsFacade extends Facade
{
    protected static $cached = false;

    protected static function getFacadeAccessor(): string
    {
        return 'automations';
    }
}

class BootOrderAutomationsBridge extends AutomationsBridge
{
    public static bool $installed = true;

    public function available(): bool
    {
        return self::$installed;
    }
}

beforeEach(function (): void {
    // Automations is not installed here; its other classes stay missing, so the
    // real bridge still reports it as unavailable in every other test.
    if (! class_exists(AutomationsBridge::FACADE)) {
        class_alias(BootOrderAutomationsFacade::class, AutomationsBridge::FACADE);
    }

    // Leadhub and the others are there from the first pass on.
    SiblingStubs::bindAll();

    BootOrderAutomationsBridge::$installed = true;
    app()->singleton(AutomationsBridge::class, fn () => new BootOrderAutomationsBridge);
    app()->forgetInstance(SiblingBridges::class);
});

$expected = [SeriesRequested::class.' '.AutomationsBridge::SERIES_TRIGGER];

it('registers the series trigger when automations is bound after the first pass', function () use ($expected): void {
    app(SiblingBridges::class)->boot(app('events'));
    expect(app(SiblingBridges::class)->booted())->toBeTrue();

    app()->instance('automations', $automations = new BootOrderAutomations);
    app(SiblingBridges::class)->boot(app('events'));

    expect($automations->registered)->toBe($expected);
});

it('registers the series trigger when automations becomes available after the first pass', function () use ($expected): void {
    app()->instance('automations', $automations = new BootOrderAutomations);
    BootOrderAutomationsBridge::$installed = false;
    app(SiblingBridges::class)->boot(app('events'));
    expect($automations->registered)->toBe([]);

    BootOrderAutomationsBridge::$installed = true;
    app(SiblingBridges::class)->boot(app('events'));

    expect($automations->registered)->toBe($expected);
});

it('registers the series trigger only once when every pass finds automations', function () use ($expected): void {
    app()->instance('automations', $automations = new BootOrderAutomations);

    app(SiblingBridges::class)->boot(app('events'));
    app(SiblingBridges::class)->boot(app('events'));

    expect($automations->registered)->toBe($expected);
});
