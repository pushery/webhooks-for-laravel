<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Dashboard\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\View as ViewFactory;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Pushery\Webhooks\Dashboard\Livewire\Concerns\InteractsWithDashboard;
use Pushery\Webhooks\Models\WebhookDelivery;

/**
 * The live "recent queue" strip: the newest deliveries for the acting tenant with a
 * status badge and an inline replay action. A live read (not the rollup), polled on
 * the panel cadence, so an operator watches deliveries land in near real time.
 *
 * `isolate: false` bundles this panel's lazy load with its siblings' into one request. Six
 * isolated ones each morph the shared parent, and on a window switch four of them arrive
 * while the components they name are being replaced — which is the `__lazyLoad not found`
 * race. See {@see WebhooksDashboardPage} for the
 * whole chain, including why taking the window out of the keys would be the worse answer.
 */
#[Lazy(isolate: false)]
final class RecentQueue extends Component
{
    use InteractsWithDashboard;

    /**
     * The row budget. Locked because it is a mount parameter and nothing else: no
     * `wire:model` binds it, and a public Livewire property that nothing binds is still
     * client input — Livewire applies an update for any public property declared on the
     * subclass, and a reader who set it to -1 got a query with no LIMIT clause at all,
     * repeated every poll interval by a tab left open.
     */
    #[Locked]
    public int $limit = 8;

    /**
     * The newest deliveries, for the view. Protected rather than public or computed, so a
     * request cannot reach a row by name, whichever Livewire release runs.
     *
     * @var Collection<int, WebhookDelivery>
     */
    protected Collection $deliveries;

    public function placeholder(): View
    {
        return ViewFactory::make('webhooks::dashboard.placeholders.table');
    }

    public function render(): View
    {
        $this->deliveries = $this->metricsFor('24h')->recentQueue($this->limit);

        return ViewFactory::make('webhooks::dashboard.livewire.recent-queue');
    }
}
