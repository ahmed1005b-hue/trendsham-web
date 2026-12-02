<?php

namespace App\Http\Controllers;

use App\Services\SizeAdvisor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** الزبون يحفظ طوله ووزنه مرة واحدة، فيظهر له المقاس المقترح على قطع اللبس. */
class SizeProfileController extends Controller
{
    public function update(Request $request, SizeAdvisor $advisor): RedirectResponse
    {
        $validated = $request->validate(SizeAdvisor::measurementRules(), SizeAdvisor::measurementMessages());
        $advisor->saveMeasurements($request->user(), $validated);

        return back()->with('success', __('حفظنا طولك ووزنك. رح نقترح عليك مقاسك على كل قطعة لبس.'));
    }
}
