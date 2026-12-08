<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Services\StaffLinks;
use App\Services\StaffSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** البحث السريع للفريق: رقم طلب، هاتف، اسم زبون أو متجر أو منتج. */
class SearchController extends Controller
{
    public function __invoke(Request $request, StaffSearch $search): View|JsonResponse
    {
        $staff = $request->user();
        $query = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $results = $search->run($staff, $query);

        if ($request->is('api/*')) {
            return response()->json(['data' => $results]);
        }

        foreach ($results as &$result) {
            $result['url'] = StaffLinks::web($staff, $result);
        }

        return view('staff.search', [
            'query' => $query,
            'results' => $results,
            'area' => $staff->isAdmin() ? 'admin' : 'employee',
        ]);
    }
}
