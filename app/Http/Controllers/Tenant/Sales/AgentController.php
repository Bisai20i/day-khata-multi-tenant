<?php

namespace App\Http\Controllers\Tenant\Sales;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class AgentController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Tenant/Sales/Agents/Index', [
            'agents' => Agent::query()->with('account:id,code')->latest()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Agent::create($this->validated($request));

        return redirect()->route('tenant.agents.index')->with('status', 'Agent added.');
    }

    public function update(Request $request, Agent $agent): RedirectResponse
    {
        $agent->update($this->validated($request));

        return redirect()->route('tenant.agents.index')->with('status', 'Agent updated.');
    }

    public function destroy(Agent $agent): RedirectResponse
    {
        if ($blocker = $agent->deletionBlocker()) {
            return back()->withErrors(['agent' => $blocker]);
        }

        try {
            $agent->delete();
        } catch (LogicException $exception) {
            return back()->withErrors(['agent' => $exception->getMessage()]);
        } catch (QueryException) {
            // A sale was saved for this agent between the check and the
            // delete; the sales.agent_id RESTRICT foreign key refused it.
            return back()->withErrors(['agent' => 'This agent is used on one or more sales and cannot be deleted. Mark the agent inactive instead.']);
        }

        return redirect()->route('tenant.agents.index')->with('status', 'Agent deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mobile_no' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'commission_rate' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'is_active' => ['boolean'],
        ]);
    }
}
