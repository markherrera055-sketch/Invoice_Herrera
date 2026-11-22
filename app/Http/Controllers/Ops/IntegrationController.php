<?php

namespace App\Http\Controllers\Ops;

use App\Models\Ops\IntegrationEvent;
use App\Services\Ops\AuditLogger;
use App\Services\Ops\IntegrationHub;
use Illuminate\Http\Request;

/**
 * Integration with the other PCFix systems: outbound event log (delivery
 * status, retry) and the inbound API reference.
 */
class IntegrationController extends OpsController
{
    public function index(Request $request)
    {
        $request->validate(['status' => 'nullable|in:pending,delivered,failed,not_configured', 'event' => 'nullable|string|max:60']);

        $query = IntegrationEvent::query()->forCompany($this->companyId());

        if ($s = $request->input('status')) {
            $query->where('status', $s);
        }

        if ($e = $request->input('event')) {
            $query->where('event', 'like', $e . '%');
        }

        return view('ops::integrations.index', [
            'events' => $query->orderByDesc('id')->paginate(40)->withQueryString(),
            'counts' => IntegrationEvent::query()->forCompany($this->companyId())->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status'),
            'targets' => config('pcfix.integrations.targets'),
            'signed' => (bool) config('pcfix.integrations.secret'),
        ]);
    }

    public function show(string $id)
    {
        return view('ops::integrations.show', ['event' => IntegrationEvent::forCompanyOrFail($this->companyId(), $id)]);
    }

    public function retry(string $id)
    {
        $event = IntegrationEvent::forCompanyOrFail($this->companyId(), $id);
        $ok = IntegrationHub::retry($event);

        AuditLogger::log($this->companyId(), 'integration.retried', $event, ['event' => $event->event, 'target' => $event->target, 'ok' => $ok], $this->user()->id);

        return $ok
            ? $this->done("Event {$event->event} delivered to {$event->target}.")
            : back()->withErrors(['event' => "Delivery to {$event->target} failed: " . ($event->fresh()->last_error ?: 'no target URL configured')]);
    }

    public function api()
    {
        return view('ops::integrations.api', ['base' => url('/api/v1/pcfix')]);
    }
}
