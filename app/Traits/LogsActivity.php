<?php

namespace App\Traits;

use App\Services\LogAktivitasService;

trait LogsActivity
{
    public static function bootLogsActivity(): void
    {
        static::created(function ($model) {
            $model->recordActivity('CREATE', 'Menambahkan data baru', null, $model->getAttributes());
        });

        static::updated(function ($model) {
            $changes = $model->getChanges();
            $original = array_intersect_key($model->getOriginal(), $changes);

            $model->recordActivity('UPDATE', 'Memperbarui data', $original, $changes);
        });

        static::deleted(function ($model) {
            $model->recordActivity('DELETE', 'Menghapus data', $model->getOriginal(), null, 'danger');
        });
    }

    protected function recordActivity(string $action, string $deskripsiPrefix, ?array $old, ?array $new, string $severity = 'info'): void
    {
        $modelName = class_basename($this);
        $primaryKey = $this->getKey();

        LogAktivitasService::log([
            'module'       => strtoupper($modelName),
            'action'       => $action,
            'severity'     => $severity,
            'description'  => "{$deskripsiPrefix} pada modul {$modelName} (ID: {$primaryKey})",
            'subject_type' => get_class($this),
            'subject_id'   => (string)$primaryKey,
            'old_data'     => $old,
            'new_data'     => $new,
        ]);
    }
}
