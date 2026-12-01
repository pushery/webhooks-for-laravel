{{-- Hourly activity: delivered / pending / failed stacked per hour across the
     window. Rendered as token-styled stacked bars (the documented plain-Blade
     escape hatch) so it needs no compiled chart-adapter bundle to draw and stays
     server-renderable. Each bar carries an accessible label for screen readers. --}}
@php($rows = $this->hourly)
@php($peak = $this->peak)
<div class="wh-dash-activity" wire:key="hourly-activity" wire:poll.{{ config('webhooks.dashboard.poll_interval', '30s') }}>
    <x-wirekit::card>
        <x-wirekit::card.header>
            <x-wirekit::heading :level="2" size="sm">{{ __('webhooks::dashboard.activity.title') }}</x-wirekit::heading>
        </x-wirekit::card.header>
        <x-wirekit::card.body>
            @if ($rows->isEmpty())
                <x-wirekit::empty-state
                    icon="dashboard"
                    :title="__('webhooks::dashboard.empty.no_activity.title')"
                    :description="__('webhooks::dashboard.empty.no_activity.description')"
                />
            @else
                <div class="wh-dash-activity-legend mb-[var(--space-wk-sm)] flex flex-wrap gap-[var(--padding-wk-x-md)]">
                    <x-wirekit::text as="span" size="sm" class="inline-flex items-center gap-[var(--gap-wk-sm)]">
                        <span class="inline-block size-3 rounded-[var(--radius-wk-sm)] bg-[var(--color-wk-success)]" aria-hidden="true"></span>
                        {{ __('webhooks::dashboard.activity.delivered') }}
                    </x-wirekit::text>
                    <x-wirekit::text as="span" size="sm" class="inline-flex items-center gap-[var(--gap-wk-sm)]">
                        <span class="inline-block size-3 rounded-[var(--radius-wk-sm)] bg-[var(--color-wk-warning)]" aria-hidden="true"></span>
                        {{ __('webhooks::dashboard.activity.pending') }}
                    </x-wirekit::text>
                    <x-wirekit::text as="span" size="sm" class="inline-flex items-center gap-[var(--gap-wk-sm)]">
                        <span class="inline-block size-3 rounded-[var(--radius-wk-sm)] bg-[var(--color-wk-danger)]" aria-hidden="true"></span>
                        {{ __('webhooks::dashboard.activity.failed') }}
                    </x-wirekit::text>
                </div>

                {{-- The plot height is a package custom property, so a host that gives the
                     panel a different amount of room retunes it in one place instead of
                     forking the view. --}}
                {{-- The scroll container and the bar min-width belong together, and without them the
                     plot goes blank exactly when there is traffic to see. Each bar is `flex: 1 1 0%`
                     in a row with a fixed gap, and a flex gap never shrinks: once the gaps alone are
                     wider than the plot, the free space is negative, and because the flex-basis is
                     0 each bar's scaled shrink factor is 0 too — so nothing shrinks and every bar
                     sits at 0px. The WireKit card around this is `overflow-hidden`, so not even a
                     scrollbar would hint at it. That starts at about 90 buckets at 1280px and about
                     42 on a 390px phone, and the 30d window can produce 720.

                     `tabindex="0"` with a role and a name because WCAG 2.1.1 requires a
                     scrolling region to be reachable by keyboard; WireKit's own table does the
                     same thing for the same reason. --}}
                <div
                    class="wh-dash-activity-plot overflow-x-auto"
                    tabindex="0"
                    role="region"
                    aria-label="{{ __('webhooks::dashboard.a11y.deliveries_per_hour') }}"
                >
                <div class="wh-dash-activity-bars flex h-[var(--wh-chart-height,10rem)] items-end gap-[var(--gap-wk-sm)]" role="list" aria-label="{{ __('webhooks::dashboard.a11y.deliveries_per_hour') }}">
                    {{-- `h-full` on the bar is the whole of the drawing fix. The row aligns its entries with
                         `items-end`, which sizes an entry to its content instead of stretching it, and without a
                         height of its own every percentage inside the bar resolved to zero: a bar labeled
                         "1 total, 1 delivered" rendered 709 pixels wide and 0 tall. The max-width keeps a window
                         with a single hour from drawing one bar across the whole panel. --}}
                    @foreach ($rows as $row)
                        @php($total = (int) $row->total)
                        @php($delivered = (int) $row->delivered)
                        @php($pending = (int) $row->pending)
                        @php($failed = (int) $row->failed)
                        @php($barHeight = (int) round($total / $peak * 100))
                        @php($hour = \Pushery\Webhooks\Dashboard\DashboardTimezone::apply(\Illuminate\Support\Carbon::parse((string) $row->bucket))->settings(['locale' => app()->getLocale()])->translatedFormat(__('webhooks::dashboard.formats.hour_bucket')))
                        <div
                            class="wh-dash-activity-bar h-full min-w-[3px] max-w-[var(--wh-chart-bar-max-width,2rem)] flex-1"
                            role="listitem"
                            {{-- Four trans_choice calls rather than one __() with four numbers.
                                 Every one of these counts decides an adjective's form,
                                 `trans_choice` takes one count per string, and there are four — so
                                 a single sentence froze all four adjectives in the plural and every
                                 bucket holding exactly one delivery announced "1 livrées". That is
                                 the common bucket: a thirty-day window renders up to 720 of them
                                 and most are sparse.

                                 Joined here rather than in the lang file because the pieces are a
                                 list — its order is not grammar, so nothing a translator needs is
                                 taken away by assembling it. --}}
                            aria-label="{{ $hour.': '.implode(', ', [
                                trans_choice('webhooks::dashboard.a11y.hour_summary.total', $total, ['count' => $total]),
                                trans_choice('webhooks::dashboard.a11y.hour_summary.delivered', $delivered, ['count' => $delivered]),
                                trans_choice('webhooks::dashboard.a11y.hour_summary.pending', $pending, ['count' => $pending]),
                                trans_choice('webhooks::dashboard.a11y.hour_summary.failed', $failed, ['count' => $failed]),
                            ]) }}"
                            title="{{ __('webhooks::dashboard.activity.bar_title', ['hour' => $hour, 'total' => $total]) }}"
                            {{-- The moment of the bucket, not its text: the database writes the text in the zone of its session. --}}
                            wire:key="hour-{{ \Illuminate\Support\Carbon::parse((string) $row->bucket)->getTimestamp() }}"
                        >
                            <div class="flex h-full flex-col justify-end">
                                <div class="flex w-full flex-col-reverse overflow-hidden rounded-t-[var(--radius-wk-sm)]" style="height: {{ max($barHeight, $total > 0 ? 2 : 0) }}%;">
                                    @if ($delivered > 0)
                                        <div class="bg-[var(--color-wk-success)]" style="height: {{ round($delivered / max($total, 1) * 100) }}%"></div>
                                    @endif
                                    @if ($pending > 0)
                                        <div class="bg-[var(--color-wk-warning)]" style="height: {{ round($pending / max($total, 1) * 100) }}%"></div>
                                    @endif
                                    @if ($failed > 0)
                                        <div class="bg-[var(--color-wk-danger)]" style="height: {{ round($failed / max($total, 1) * 100) }}%"></div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
                </div>
            @endif
        </x-wirekit::card.body>
    </x-wirekit::card>
</div>
