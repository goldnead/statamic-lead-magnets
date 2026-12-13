<?php

use Goldnead\LeadMagnets\Events\ResourceDelivered;
use Goldnead\LeadMagnets\Events\SeriesRequested;
use Goldnead\LeadMagnets\Integrations\AutomationsBridge;
use Goldnead\LeadMagnets\LeadMagnetsManager;
use Goldnead\LeadMagnets\Models\Grant;
use Goldnead\LeadMagnets\Models\Resource;
use Goldnead\LeadMagnets\Services\DeliveryService;
use Goldnead\LeadMagnets\Tests\Fixtures\SiblingStubs;
use Illuminate\Support\Facades\Event;

/*
 * A resource that delivers a file can name a mail series (`delivery_series`).
 * The file mail goes out as before; after it, the series is asked to start
 * once, for an address that has not been through it. Only an access resource
 * lets a series replace the delivery mail (see AccessDeliveryTest).
 */

class FileSeriesStub extends AutomationsBridge
{
    public static ?bool $live = true;

    /** @var list<string> */
    public static array $ran = [];

    public function isLive(string $handle): ?bool
    {
        return self::$live;
    }

    public function takesOver(string $handle, string $email): bool
    {
        return self::$live === true && ! in_array($email, self::$ran, true);
    }
}

beforeEach(function (): void {
    FileSeriesStub::$live = true;
    FileSeriesStub::$ran = [];

    SiblingStubs::bindAll();
    app()->singleton(AutomationsBridge::class, fn () => new FileSeriesStub);
});

function requestAndConfirmFile(string $handle, string $email): Grant
{
    $manager = app(LeadMagnetsManager::class);
    $manager->request(Resource::query()->where('handle', $handle)->firstOrFail(), $email);

    return $manager->confirm(tokenFromLastConfirmationMail())->refresh();
}

it('asks the series to start after the file mail, and still sends the file mail', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => 'leitfaden-serie']);
    Event::fake([SeriesRequested::class]);

    $grant = requestAndConfirmFile('leitfaden', 'reader@example.com');

    // Confirmation mail plus the unchanged delivery mail with the download link.
    expect(sentMailCount())->toBe(2)
        ->and($grant->delivered_at)->not->toBeNull();

    Event::assertDispatchedTimes(SeriesRequested::class, 1);
    Event::assertDispatched(SeriesRequested::class, fn (SeriesRequested $e) => $e->grant->is($grant));
});

it('does not start a series for a resource without one', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => null]);
    Event::fake([SeriesRequested::class]);

    requestAndConfirmFile('leitfaden', 'reader@example.com');

    expect(sentMailCount())->toBe(2);
    Event::assertNotDispatched(SeriesRequested::class);
});

it('does not start the series when it is switched off, and sends the file mail', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => 'leitfaden-serie']);
    FileSeriesStub::$live = false;
    Event::fake([SeriesRequested::class]);

    requestAndConfirmFile('leitfaden', 'reader@example.com');

    expect(sentMailCount())->toBe(2);
    Event::assertNotDispatched(SeriesRequested::class);
});

it('does not start the series again for an address that has been through it', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => 'leitfaden-serie']);
    FileSeriesStub::$ran = ['reader@example.com'];
    Event::fake([SeriesRequested::class]);

    requestAndConfirmFile('leitfaden', 'reader@example.com');

    expect(sentMailCount())->toBe(2);
    Event::assertNotDispatched(SeriesRequested::class);
});

it('does not start the series a second time when the file mail is sent again', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => 'leitfaden-serie']);
    Event::fake([SeriesRequested::class]);

    $grant = requestAndConfirmFile('leitfaden', 'reader@example.com');
    app(DeliveryService::class)->deliver($grant->refresh());

    expect(sentMailCount())->toBe(3);
    Event::assertDispatchedTimes(SeriesRequested::class, 1);
});

it('keeps the delivery working when the series start fails', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => 'leitfaden-serie']);
    Event::listen(SeriesRequested::class, function (): void {
        throw new RuntimeException('automations down');
    });

    $grant = requestAndConfirmFile('leitfaden', 'reader@example.com');

    expect(sentMailCount())->toBe(2)
        ->and($grant->delivered_at)->not->toBeNull();
});

it('describes the trigger: payload with subscriber and resource, matched by resource handle', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => 'leitfaden-serie']);
    $grant = requestAndConfirmFile('leitfaden', 'Reader@Example.com');
    $grant->forceFill(['meta' => ['name' => 'Anna Beispiel']])->save();

    $definition = AutomationsBridge::seriesTrigger();
    $event = new SeriesRequested($grant->refresh());

    expect($definition['handle'])->toBe('lead-magnets.series.requested');

    $payload = ($definition['payload'])($event);
    expect($payload['subscriber']['email'])->toBe($grant->email)
        ->and($payload['subscriber']['first_name'])->toBe('Anna')
        ->and($payload['resource']['handle'])->toBe('leitfaden');

    expect(($definition['matches'])($event, ['resource' => 'leitfaden']))->toBeTrue()
        ->and(($definition['matches'])($event, ['resource' => 'anderes']))->toBeFalse()
        ->and(($definition['matches'])($event, []))->toBeFalse();
});

it('leaves ResourceDelivered alone: it still fires once for the file mail', function (): void {
    makeResource(['handle' => 'leitfaden', 'delivery_series' => 'leitfaden-serie']);
    Event::fake([ResourceDelivered::class, SeriesRequested::class]);

    requestAndConfirmFile('leitfaden', 'reader@example.com');

    Event::assertDispatchedTimes(ResourceDelivered::class, 1);
});
