<?php

namespace App\Http\Controllers;

use App\Modules\Material\Domain\Models\Material;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class DisplayController extends Controller
{
    /**
     * Show the real-time surgery display (TV Kiosk).
     *
     * Protected by 'signed' middleware in routes.
     */
    public function show(Request $request, Surgery $surgery)
    {
        // URL assinada sem validade tem assinatura correta para sempre: é recusada.
        abort_unless($request->has('expires'), 403);

        // A tela fica exposta numa sala: nunca o model inteiro, só o que ela mostra.
        return view('display.surgery', [
            'surgeryId'       => $surgery->id,
            'patientInitials' => $this->initials($surgery->paciente),
            'procedure'       => $surgery->procedimento,
            'hospital'        => $surgery->hospital,
            'materials'       => $this->materialRows($surgery),
        ]);
    }

    /**
     * Generate a signed URL for the TV display.
     * Accessible only by admins/auditors.
     */
    public function generateUrl(Surgery $surgery)
    {
        $url = URL::temporarySignedRoute(
            'display.surgery',
            now()->addHours(config('kiosk.url_ttl_hours')),
            ['surgery' => $surgery->id],
        );

        return response()->json([
            'url' => $url
        ]);
    }

    /**
     * API endpoint to get current materials status for a surgery.
     * Used by the Kiosk for real-time list refreshing.
     */
    public function materialsStatus(Surgery $surgery)
    {
        return response()->json([
            'materials' => $this->materialRows($surgery),
        ]);
    }

    private function materialRows(Surgery $surgery): Collection
    {
        return $surgery->materials()
            ->orderBy('surgery_material.updated_at', 'desc')
            ->get()
            ->map(fn (Material $material) => [
                'id'           => $material->id,
                'nome'         => $material->nome,
                'lote'         => $material->lote,
                'numero_serie' => $material->numero_serie,
                'pivot'        => ['acao' => $material->pivot->acao],
            ]);
    }

    /** "Maria da Silva" vira "M. S.": partículas do nome não entram. */
    private function initials(string $name): string
    {
        return Str::of($name)->squish()->explode(' ')
            ->reject(fn (string $word) => $word === '' || in_array(Str::lower($word), ['da', 'de', 'do', 'das', 'dos', 'e'], true))
            ->map(fn (string $word) => Str::upper(Str::substr($word, 0, 1)) . '.')
            ->implode(' ');
    }
}
