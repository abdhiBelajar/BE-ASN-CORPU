<?php

namespace App\Services\Kms;

use App\Models\Kms\KmsGuideline;
use App\Models\Kms\KmsSetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Layanan pembacaan dan pengelolaan Panduan Konten serta parameter teknis KMS.
 */
class KmsGuidelineService
{
    private const SETTINGS_CACHE_KEY = 'kms:settings:typed:v2';
    private const GUIDELINES_CACHE_KEY = 'kms:guidelines:active:v2';
    private const LEGACY_SETTINGS_CACHE_KEY = 'kms:settings:typed';
    private const LEGACY_GUIDELINES_CACHE_KEY = 'kms:guidelines:active';

    public function getActiveGuidelines(): Collection
    {
        $cached = Cache::get(self::GUIDELINES_CACHE_KEY);
        if (!is_array($cached)) {
            Cache::forget(self::GUIDELINES_CACHE_KEY);
            $cached = Cache::remember(self::GUIDELINES_CACHE_KEY, 300, function () {
                return KmsGuideline::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get()
                    ->map(fn (KmsGuideline $g) => [
                        'guideline_id' => $g->guideline_id,
                        'section_key' => $g->section_key,
                        'title' => $g->title,
                        'subtitle' => $g->subtitle,
                        'content_body' => $g->content_body,
                        'checklist_items' => $g->checklist_items ?? [],
                        'sort_order' => $g->sort_order,
                        'is_active' => (bool) $g->is_active,
                        'updated_at' => $g->updated_at?->toIso8601String(),
                    ])
                    ->values()
                    ->all();
            });
        }

        return collect(is_array($cached) ? $cached : []);
    }

    /**
     * Mengembalikan seluruh pengaturan bertipe sebagai map [setting_key => typed_value].
     *
     * @return array<string, mixed>
     */
    public function getAllTypedSettings(): array
    {
        $cached = Cache::get(self::SETTINGS_CACHE_KEY);
        if (!is_array($cached)) {
            Cache::forget(self::SETTINGS_CACHE_KEY);
            $cached = Cache::remember(self::SETTINGS_CACHE_KEY, 300, function () {
                return KmsSetting::query()
                    ->orderBy('setting_key')
                    ->get()
                    ->mapWithKeys(fn (KmsSetting $s) => [$s->setting_key => $s->typedValue()])
                    ->all();
            });
        }

        return is_array($cached) ? $cached : [];
    }

    public function getSetting(string $key, mixed $default = null): mixed
    {
        $settings = $this->getAllTypedSettings();

        return $settings[$key] ?? $default;
    }

    public function updateGuideline(string $sectionKey, array $data, string $actorId): KmsGuideline
    {
        $guideline = KmsGuideline::query()->where('section_key', $sectionKey)->firstOrFail();

        $guideline->update([
            'title' => $data['title'],
            'subtitle' => $data['subtitle'] ?? $guideline->subtitle,
            'content_body' => $data['content_body'],
            'checklist_items' => $data['checklist_items'] ?? $guideline->checklist_items,
            'is_active' => $data['is_active'] ?? $guideline->is_active,
            'updated_by' => $actorId,
        ]);

        $this->clearCache();

        return $guideline->fresh();
    }

    public function updateSettings(array $pairs, string $actorId): array
    {
        foreach ($pairs as $key => $value) {
            $setting = KmsSetting::query()->where('setting_key', $key)->first();
            if (!$setting) {
                continue;
            }

            $serialized = match ($setting->value_type) {
                'json' => json_encode(is_array($value) ? array_values($value) : [$value]),
                'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
                default => (string) $value,
            };

            $setting->update([
                'setting_value' => $serialized,
                'updated_by' => $actorId,
            ]);
        }

        $this->clearCache();

        return $this->getAllTypedSettings();
    }

    public function clearCache(): void
    {
        Cache::forget(self::SETTINGS_CACHE_KEY);
        Cache::forget(self::GUIDELINES_CACHE_KEY);
        Cache::forget(self::LEGACY_SETTINGS_CACHE_KEY);
        Cache::forget(self::LEGACY_GUIDELINES_CACHE_KEY);
    }
}
