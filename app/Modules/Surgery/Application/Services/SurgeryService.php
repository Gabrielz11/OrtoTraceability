<?php

namespace App\Modules\Surgery\Application\Services;

use App\Modules\Surgery\Domain\Events\SurgeryCancelled;
use App\Modules\Surgery\Domain\Events\SurgeryCompleted;
use App\Modules\Surgery\Domain\Events\SurgeryCreated;
use App\Modules\Surgery\Domain\Events\SurgeryUpdated;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\LocationProvisioner;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class SurgeryService
{
    public function __construct(private readonly LocationProvisioner $locations) {}

    public function store(array $data): Surgery
    {
        // O hospital novo só fica cadastrado se a cirurgia for gravada.
        $surgery = DB::transaction(fn () => Surgery::create($this->withHospital($data)), 3);

        Event::dispatch(new SurgeryCreated(
            surgeryId:  $surgery->id,
            actorId:    auth()->id(),
            actorRole:  auth()->user()->role ?? 'admin',
            occurredAt: now()->toISOString(),
            after:      $surgery->getAttributes(),
            metadata:   ['ip' => request()->ip()],
        ));

        return $surgery;
    }

    public function update(Surgery $surgery, array $data): Surgery
    {
        $oldStatus = $surgery->status;
        $original = $surgery->getOriginal();

        // Mudança de status (inclusive cancelamento) espera os movimentos em andamento no caso.
        $data = DB::transaction(function () use ($surgery, $data) {
            Surgery::whereKey($surgery->id)->lockForUpdate()->first();
            $data = $this->withHospital($data);
            $surgery->update($data);

            return $data;
        }, 3);

        $before = array_intersect_key($original, $data);
        $after = $surgery->getChanges();

        if (!empty($after)) {
            Event::dispatch(new SurgeryUpdated(
                surgeryId:  $surgery->id,
                actorId:    auth()->id(),
                actorRole:  auth()->user()->role ?? 'admin',
                occurredAt: now()->toISOString(),
                before:     $before,
                after:      $after,
                metadata:   ['ip' => request()->ip()],
            ));
        }

        // Dispatch specific status-transition events
        if ($oldStatus !== $surgery->status) {
            match ($surgery->status) {
                'realizada' => Event::dispatch(new SurgeryCompleted(
                    surgeryId:  $surgery->id,
                    actorId:    auth()->id(),
                    actorRole:  auth()->user()->role ?? 'admin',
                    occurredAt: now()->toISOString(),
                    metadata:   ['previous_status' => $oldStatus, 'ip' => request()->ip()],
                )),
                'cancelada' => Event::dispatch(new SurgeryCancelled(
                    surgeryId:  $surgery->id,
                    actorId:    auth()->id(),
                    actorRole:  auth()->user()->role ?? 'admin',
                    occurredAt: now()->toISOString(),
                    metadata:   ['previous_status' => $oldStatus, 'ip' => request()->ip()],
                )),
                default => null,
            };
        }

        return $surgery;
    }

    /**
     * Troca o hospital escolhido (`hospital_organization_id`) ou informado pelo nome (`hospital`) pelo vínculo
     * e pelo nome cadastrado. Sem nenhum dos dois, os dados seguem como vieram.
     */
    private function withHospital(array $data): array
    {
        $id = $data['hospital_organization_id'] ?? null;
        $name = $data['hospital'] ?? null;
        unset($data['hospital_organization_id']);

        if ($id) {
            $hospital = Organization::where('kind', 'hospital')->findOrFail($id);
            $this->locations->hospitalCase($hospital);
        } elseif ($name) {
            $hospital = $this->locations->hospital(auth()->user()->tenant_id, $name);
        } else {
            return $data;
        }

        return ['hospital_organization_id' => $hospital->id, 'hospital' => $hospital->name] + $data;
    }

    public function delete(Surgery $surgery): void
    {
        // O lock exclusivo impede que um movimento entre depois da conferência feita pelo model.
        DB::transaction(function () use ($surgery) {
            Surgery::whereKey($surgery->id)->lockForUpdate()->first();
            $surgery->delete();
        }, 3);
    }
}
