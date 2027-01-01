<?php

namespace App\Modules\Traceability\Application\Services;

use App\Modules\Traceability\Domain\Models\Location;
use App\Modules\Traceability\Domain\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Garante os locais de que o ledger precisa. Pode ser chamado repetidas vezes e por pedidos simultâneos:
 * cada registro tem um código previsível, protegido pela unicidade (tenant, código).
 */
class LocationProvisioner
{
    /** kind => [código, nome] */
    private const BASE = [
        'warehouse'         => ['WAREHOUSE', 'Almoxarifado'],
        'transit'           => ['TRANSIT', 'Trânsito'],
        'return_inspection' => ['RETURN-INSPECTION', 'Inspeção de devolução'],
        'quarantine'        => ['QUARANTINE', 'Quarentena'],
    ];

    /** @return array<string, Location> por `kind` */
    public function base(int $tenantId): array
    {
        $this->refuseOtherTenant($tenantId);
        $locations = [];

        foreach (self::BASE as $kind => [$code, $name]) {
            $locations[$kind] = Location::forTenant($tenantId)->where('kind', $kind)->orderBy('id')->first()
                ?? $this->createOnce(Location::class, ['tenant_id' => $tenantId, 'code' => $code], ['name' => $name, 'kind' => $kind]);
        }

        return $locations;
    }

    /** O hospital de mesmo nome (sem diferença de maiúsculas e de espaços nas pontas) ou um novo, já com o local do caso. */
    public function hospital(int $tenantId, string $name): Organization
    {
        $this->refuseOtherTenant($tenantId);
        $wanted = self::normalize($name);

        $hospital = Organization::forTenant($tenantId)->where('kind', 'hospital')->orderBy('id')->get()
            ->first(fn (Organization $organization) => self::normalize($organization->name) === $wanted)
            ?? $this->createOnce(
                Organization::class,
                ['tenant_id' => $tenantId, 'code' => 'HOSP-' . sha1($wanted)],
                ['name' => Str::trim($name), 'kind' => 'hospital'],
            );

        $this->hospitalCase($hospital);

        return $hospital;
    }

    public function hospitalCase(Organization $hospital): Location
    {
        $this->refuseOtherTenant($hospital->tenant_id);

        return Location::forTenant($hospital->tenant_id)
            ->where('organization_id', $hospital->id)->where('kind', 'hospital_case')->orderBy('id')->first()
            ?? $this->createOnce(
                Location::class,
                ['tenant_id' => $hospital->tenant_id, 'code' => 'CASE-' . $hospital->id],
                ['organization_id' => $hospital->id, 'name' => Str::limit($hospital->name, 250, ''), 'kind' => 'hospital_case'],
            );
    }

    /**
     * Liga as cirurgias que só têm o nome do hospital, inclusive as excluídas. Sem nome, continuam sem hospital.
     * Uso em migration e seed: não aceita usuário autenticado de outro tenant.
     */
    public function linkSurgeries(): void
    {
        $hospitals = [];

        DB::table('surgeries')
            ->whereNull('hospital_organization_id')
            ->whereNotNull('tenant_id')
            ->select('id', 'tenant_id', 'hospital')
            ->chunkById(200, function ($surgeries) use (&$hospitals) {
                foreach ($surgeries as $surgery) {
                    $name = self::normalize((string) $surgery->hospital);

                    if ($name === '') {
                        continue;
                    }

                    $hospitals[$surgery->tenant_id][$name] ??= $this->hospital((int) $surgery->tenant_id, $surgery->hospital)->id;

                    DB::table('surgeries')->where('id', $surgery->id)
                        ->update(['hospital_organization_id' => $hospitals[$surgery->tenant_id][$name]]);
                }
            });
    }

    private static function normalize(string $name): string
    {
        return mb_strtolower(Str::trim($name));
    }

    /** O model troca o tenant informado pelo do usuário; melhor recusar do que gravar no lugar errado. */
    private function refuseOtherTenant(int $tenantId): void
    {
        if (auth()->hasUser() && auth()->user()->tenant_id !== $tenantId) {
            throw new LogicException('Não é possível provisionar locais de outro tenant.');
        }
    }

    /**
     * @param class-string<Model>  $model
     * @param array<string, mixed> $key   colunas da unicidade
     */
    private function createOnce(string $model, array $key, array $values): Model
    {
        try {
            return DB::transaction(fn () => $model::create($key + $values));
        } catch (UniqueConstraintViolationException) {
            // Leitura com lock: dentro de uma transação, o MySQL não mostraria o registro de quem venceu.
            return $model::forTenant($key['tenant_id'])->where('code', $key['code'])->sharedLock()->firstOrFail();
        }
    }
}
