<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Lead;
use App\Models\Setting;
use App\Services\Growth\ClientOpportunities;
use App\Services\Growth\Packages;
use App\Services\Growth\PublicTests;
use App\Services\Leads\PublicAuditForm;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Zarabianie bez maili „na zimno”: okazje u obecnych klientów, testy stron, pakiety i polecenia. */
class GrowthController extends Controller
{
    public function opportunities(ClientOpportunities $opportunities)
    {
        $clients = $opportunities->all();

        return Inertia::render('growth/opportunities', [
            'clients' => $clients,
            'totals' => ['once' => $clients->sum('once'), 'monthly' => $clients->sum('monthly')],
            'to_audit' => $clients->filter(fn ($c) => in_array('audit', array_column($c['items'], 'type'), true))->count(),
        ]);
    }

    public function audits(Request $request, ClientOpportunities $opportunities)
    {
        $n = $opportunities->auditStale($request->user()->id);

        return back()->with('success', $n ? "Uruchomiono audyt {$n} stron – idą po kolei, każda 1–2 minuty." : 'Strony klientów mają już świeże audyty albo audyt trwa.');
    }

    public function index()
    {
        $month = now()->subDays(30);
        $form = Lead::where('source', PublicAuditForm::SOURCE)->where('created_at', '>=', $month);

        return Inertia::render('growth/index', [
            'enabled' => PublicAuditForm::enabled(),
            'free_url' => route('public.free-audit'),
            'tests' => collect(PublicTests::TESTS)->map(fn ($t, $slug) => ['slug' => $slug, 'short' => $t['short'], 'title' => $t['title'], 'post' => $t['post'],
                'url' => route('public.test', $slug)])->values(),
            'by_test' => (clone $form)->selectRaw("coalesce(test, '') as k, count(*) as n")->groupBy('test')->pluck('n', 'k'),
            'by_campaign' => (clone $form)->selectRaw("coalesce(campaign, '') as k, count(*) as n")->groupBy('campaign')->pluck('n', 'k'),
            'stats' => [
                'forms' => (clone $form)->count(),
                'contacts' => Lead::where('wants_contact_at', '>=', $month)->count(),
                'letters' => Lead::where('contact_channel', 'letter')->where('contacted_at', '>=', $month)->count(),
                'letters_opened' => Lead::where('contact_channel', 'letter')->where('contacted_at', '>=', $month)->whereNotNull('report_viewed_at')->count(),
                'referrals' => Lead::whereNotNull('referred_by')->count(),
            ],
            'packages' => Packages::all(),
            'referral_text' => Setting::get('referral_text'),
            'referrers' => Client::active()->where('is_demo', false)->whereNull('agency_id')->orderBy('name')->get()
                ->map(fn (Client $c) => ['id' => $c->id, 'name' => $c->name, 'url' => $c->referralUrl()]),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'packages' => 'sometimes|array|max:8',
            'packages.*.name' => 'required|string|max:120|distinct',
            'packages.*.text' => 'nullable|string|max:300',
            'packages.*.price' => 'required|numeric|min:0|max:1000000',
            'packages.*.monthly' => 'required|boolean',
            'packages.*.active' => 'required|boolean',
            'referral_text' => 'sometimes|nullable|string|max:400',
        ], [], ['packages.*.name' => 'nazwa pakietu', 'packages.*.price' => 'cena']);
        if (isset($data['packages'])) {
            Packages::save($data['packages']);
        }
        if (array_key_exists('referral_text', $data)) {
            Setting::put(['referral_text' => $data['referral_text']]);
        }

        return back()->with('success', 'Zapisano.');
    }
}
