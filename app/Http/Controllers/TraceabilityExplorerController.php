<?php

namespace App\Http\Controllers;

use App\Http\Resources\TraceabilityExplorerResource;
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
            return response()->json((new TraceabilityExplorerResource($result))->resolve($request));
        }

        return view('traceability.explorer', ['result' => $result]);
    }
}
