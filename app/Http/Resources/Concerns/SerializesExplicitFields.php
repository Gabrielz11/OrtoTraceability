<?php

namespace App\Http\Resources\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Serialização por lista explícita, comum aos resources que devolvem cirurgia, usuário ou evidência.
 * Da cirurgia e do usuário, apenas o que identifica o caso e o responsável (sem paciente, médico,
 * observações ou e-mail). Da evidência, nunca o caminho do arquivo no servidor.
 */
trait SerializesExplicitFields
{
    private const SURGERY = ['id', 'data_hora', 'procedimento', 'hospital', 'status'];

    private const ACTOR = ['id', 'name'];

    private const EVIDENCE = [
        'id', 'tenant_id', 'uuid', 'original_filename', 'mime_type', 'byte_size', 'sha256', 'version',
        'supersedes_id', 'status', 'source_system', 'uploaded_by', 'metadata', 'created_at', 'updated_at',
    ];

    private function surgery(?Model $surgery): ?array
    {
        return $this->only($surgery, self::SURGERY);
    }

    private function actor(?Model $user): ?array
    {
        return $this->only($user, self::ACTOR);
    }

    private function evidence(?Model $evidence): ?array
    {
        return $this->only($evidence, self::EVIDENCE);
    }

    /**
     * Campos listados que o model carregou, mais as relações listadas que já estão em memória
     * (nenhuma consulta nova).
     *
     * @param  list<string>  $fields
     * @param  array<string, callable>  $relations  chave JSON (snake_case) => serializador
     */
    private function only(?Model $model, array $fields, array $relations = []): ?array
    {
        if ($model === null) {
            return null;
        }

        $data = array_intersect_key($model->attributesToArray(), array_flip($fields));

        foreach ($relations as $key => $map) {
            $relation = Str::camel($key);

            if ($model->relationLoaded($relation)) {
                $data[$key] = $map($model->getRelation($relation));
            }
        }

        return $data;
    }
}
