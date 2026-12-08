<?php

namespace App\Models\Concerns;

use App\Models\Branch;

/**
 * Alta de un tercero (cliente, proveedor, transportista) por `identication`
 * en modelos con `SoftDeletes`. El índice único `(branch_id, identication)`
 * incluye los anulados, así que volver a registrar uno anulado no puede
 * insertar otra fila: se restaura la existente.
 */
trait RestoresTrashedByIdentification
{
    /**
     * Si la sucursal tiene uno anulado con la misma identificación, lo
     * restaura (`deleted_at` = null) con los datos nuevos, conservando su `id`
     * y su historial; si no, lo crea.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function restoreOrCreate(Branch $branch, array $attributes): self
    {
        $trashed = static::onlyTrashed()
            ->where('branch_id', $branch->id)
            ->where('identication', $attributes['identication'])
            ->first();

        if ($trashed) {
            $trashed->fill($attributes)->restore();

            return $trashed;
        }

        $model = new static($attributes);
        $model->branch_id = $branch->id;
        $model->save();

        return $model;
    }
}
