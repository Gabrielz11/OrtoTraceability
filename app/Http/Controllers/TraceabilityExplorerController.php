<?php

namespace App\Http\Controllers;

use App\Modules\Traceability\Application\Services\TraceabilityExplorerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TraceabilityExplorerController extends Controller
{
    public function __construct(
        private readonly TraceabilityExplorerService $explorer,
    ) {}

    public function index(Request $request): View|JsonResponse
    {
        $query = (string) $request->query('q', '');
        $type  = (string) $request->query('type', 'auto');

        $result = $this->explorer->explore($query, $type);

        if ($request->expectsJson()) {
            return response()->json([
                'query'              => $result['query'],
                'type'               => $result['type'],
                'found'              => $result['found'],
                'lots'               => $result['lots'],
                'serialized_units'   => $result['serialized_units'],
                'balances'           => $result['balances'],
                'state_totals'       => $result['state_totals'],
                'timeline'           => $result['timeline'],
                'impacted_surgeries' => $result['impacted_surgeries'],
                'findings'           => $result['findings'],
                'evidences'          => $result['evidences'],
            ]);
        }

        return view('traceability.explorer', ['result' => $result]);
    }
}
