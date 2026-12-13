<?php

namespace Goldnead\LeadMagnets\Integrations;

use Goldnead\LeadMagnets\Events\SeriesRequested;
use Goldnead\StatamicAutomations\Contracts\AutomationRepository;
use Goldnead\StatamicAutomations\Models\AutomationRun;

/**
 * Optional: goldnead/statamic-automations.
 *
 * One question: does a mail series take over the delivery mail for this
 * address? Asked before access is granted, because granting access is what
 * starts the series, and afterwards there would always be a run.
 *
 * "Series" is an automation, named by its handle. It takes over when it exists,
 * is switched on, and has never run for this address: a series that starts each
 * address once (`_restart_policy: ignore`) will not start again for a reader who
 * asks twice, so that reader needs the delivery mail.
 *
 * Fails to **false**: without the addon, with the series missing or switched
 * off, or when the history cannot be read, the normal delivery mail goes out.
 * Nobody is left without a mail after confirming. An unreadable history counts
 * as "had it": a second series start is the worse mistake, and the delivery mail
 * is always safe to send.
 */
class AutomationsBridge extends Bridge
{
    /** The automation trigger that starts a series for a file or link resource. */
    public const SERIES_TRIGGER = 'lead-magnets.series.requested';

    public const FACADE = 'Goldnead\StatamicAutomations\Facades\Automations';

    /**
     * Definition of the event trigger `lead-magnets.series.requested`.
     *
     * The automation's trigger node names the resource (`resource`: its handle);
     * the payload carries `subscriber` (email, first name from the name the reader
     * gave, if any), the grant and the resource, the same shape the other
     * triggers of this family use for "who is this about".
     *
     * @return array<string, mixed>
     */
    public static function seriesTrigger(): array
    {
        return [
            'handle' => self::SERIES_TRIGGER,
            'label' => (string) __('lead-magnets::automations.series_requested.label'),
            'description' => (string) __('lead-magnets::automations.series_requested.description'),
            'group' => 'Lead Magnets',
            'schema' => [[
                'handle' => 'resource',
                'label' => (string) __('lead-magnets::automations.series_requested.resource'),
                'type' => 'text',
                'required' => true,
                'help' => (string) __('lead-magnets::automations.series_requested.resource_help'),
            ]],
            'output_schema' => [
                'subscriber' => ['email' => 'string', 'first_name' => 'string'],
                'grant' => ['id' => 'integer'],
                'resource' => ['handle' => 'string', 'title' => 'string'],
            ],
            'payload' => function (SeriesRequested $event): array {
                $grant = $event->grant;
                $name = trim((string) ($grant->meta['name'] ?? ''));

                return [
                    'subscriber' => [
                        'email' => (string) $grant->email,
                        'first_name' => $name === '' ? '' : (string) preg_split('/\s+/', $name)[0],
                    ],
                    'grant' => ['id' => $grant->id],
                    'resource' => [
                        'handle' => (string) $grant->resource?->handle,
                        'title' => (string) $grant->resource?->title,
                    ],
                ];
            },
            'matches' => function (SeriesRequested $event, array $config): bool {
                $handle = trim((string) ($config['resource'] ?? ''));

                return $handle !== '' && $handle === (string) $event->grant->resource?->handle;
            },
        ];
    }

    /**
     * Register the trigger with the automations addon. Idempotent, and a
     * failure is logged, never thrown: a broken sibling must not stop a download.
     */
    public function registerSeriesTrigger(): void
    {
        if ($this->booted || ! $this->available() || ! class_exists(self::FACADE)) {
            return;
        }

        $this->attempt('automations series trigger', function (): void {
            $root = (self::FACADE)::getFacadeRoot();

            if (! is_object($root) || ! method_exists($root, 'registerEventTrigger')) {
                return;
            }

            // Before the call: a half-done registration is not retried, which would
            // add a second listener.
            $this->booted = true;
            $root->registerEventTrigger(SeriesRequested::class, self::seriesTrigger());
        });
    }

    /** @return class-string */
    protected function repository(): string
    {
        return AutomationRepository::class;
    }

    /** @return class-string */
    protected function runModel(): string
    {
        return AutomationRun::class;
    }

    public function available(): bool
    {
        return $this->enabled('automations')
            && interface_exists($this->repository())
            && class_exists($this->runModel());
    }

    /**
     * Whether the series is switched on, or null when that cannot be told.
     */
    public function isLive(string $handle): ?bool
    {
        $automation = $this->find($handle);

        return $automation === null ? null : $automation['enabled'];
    }

    /** Whether the series runs for this address now: live, and never run for it before. */
    public function takesOver(string $handle, string $email): bool
    {
        $automation = $this->find($handle);

        if ($automation === null || ! $automation['enabled']) {
            return false;
        }

        $had = $this->attempt('automations run history ['.$handle.']', fn () => $this->hasRun($automation['uuid'], mb_strtolower(trim($email))));

        return $had === false;
    }

    /**
     * @return array{uuid: string, enabled: bool}|null
     */
    protected function find(string $handle): ?array
    {
        if ($handle === '' || ! $this->available()) {
            return null;
        }

        return $this->attempt('automations lookup ['.$handle.']', function () use ($handle): ?array {
            foreach (app($this->repository())->all() as $automation) {
                if ($automation->handle === $handle) {
                    return ['uuid' => (string) $automation->uuid, 'enabled' => (bool) $automation->enabled];
                }
            }

            return null;
        });
    }

    /** Any non-test run of the automation for this address, whatever its status. */
    protected function hasRun(string $uuid, string $subjectKey): bool
    {
        return $this->runModel()::query()
            ->where('automation_uuid', $uuid)
            ->where('subject_key', $subjectKey)
            ->where('is_test', false)
            ->exists();
    }
}
