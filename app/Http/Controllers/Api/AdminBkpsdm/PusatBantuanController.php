<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class PusatBantuanController extends Controller
{
    // TIKET MANAGEMENT
    public function tiket()
    {
        $tiket = \App\Models\HelpTiket::with('pengguna', 'penangan')->get();
        return response()->json([
            'message' => 'Daftar Help Tiket',
            'data' => $tiket
        ]);
    }

    public function tanggapiTiket(\Illuminate\Http\Request $request, string $id)
    {
        $request->validate([
            'status' => 'required|in:terbuka,diproses,selesai'
        ]);

        $tiket = \App\Models\HelpTiket::findOrFail($id);
        $tiket->update([
            'status' => $request->status,
            'ditangani_oleh_pengguna_id' => $request->user()->pengguna_id,
            'diselesaikan_pada' => $request->status === 'selesai' ? now() : null
        ]);

        return response()->json([
            'message' => 'Status tiket berhasil diupdate',
            'data' => $tiket
        ]);
    }

    // FAQ MANAGEMENT
    public function faq()
    {
        $faq = \App\Models\Faq::orderBy('urutan')->orderBy('faq_id')->get();
        return response()->json([
            'message' => 'Daftar FAQ',
            'data' => $faq
        ]);
    }

    public function storeFaq(\Illuminate\Http\Request $request)
    {
        $validated = $request->validate([
            'pertanyaan' => 'required|string|max:255',
            'jawaban' => 'required|string',
            'kategori' => 'nullable|string|max:100',
            'urutan' => 'nullable|integer|min:0'
        ], [
            'pertanyaan.required' => 'Pertanyaan FAQ wajib diisi.',
            'pertanyaan.max' => 'Pertanyaan FAQ maksimal 255 karakter.',
            'jawaban.required' => 'Jawaban FAQ wajib diisi.',
            'kategori.max' => 'Kategori FAQ maksimal 100 karakter.',
            'urutan.integer' => 'Urutan FAQ harus berupa bilangan bulat.',
            'urutan.min' => 'Urutan FAQ tidak boleh negatif.',
        ]);

        $faq = \App\Models\Faq::create([
            'pertanyaan' => trim($validated['pertanyaan']),
            'jawaban' => trim($validated['jawaban']),
            'kategori' => isset($validated['kategori']) && trim($validated['kategori']) !== '' ? trim($validated['kategori']) : null,
            'urutan' => $validated['urutan'] ?? 0,
            'dibuat_oleh_pengguna_id' => $request->user()->pengguna_id
        ]);

        \App\Services\LogAktivitasService::log([
            'module' => 'FAQ',
            'action' => 'CREATE',
            'severity' => 'info',
            'description' => "Admin BKPSDM menambahkan FAQ: '{$faq->pertanyaan}'",
            'subject_type' => \App\Models\Faq::class,
            'subject_id' => $faq->faq_id,
            'new_data' => $faq->toArray(),
        ]);

        return response()->json([
            'message' => 'FAQ berhasil ditambahkan',
            'data' => $faq
        ], 201);
    }

    public function updateFaq(\Illuminate\Http\Request $request, string $id)
    {
        $faq = \App\Models\Faq::findOrFail($id);

        $validated = $request->validate([
            'pertanyaan' => 'sometimes|required|string|max:255',
            'jawaban' => 'sometimes|required|string',
            'kategori' => 'nullable|string|max:100',
            'urutan' => 'nullable|integer|min:0'
        ], [
            'pertanyaan.required' => 'Pertanyaan FAQ wajib diisi.',
            'pertanyaan.max' => 'Pertanyaan FAQ maksimal 255 karakter.',
            'jawaban.required' => 'Jawaban FAQ wajib diisi.',
            'kategori.max' => 'Kategori FAQ maksimal 100 karakter.',
            'urutan.integer' => 'Urutan FAQ harus berupa bilangan bulat.',
            'urutan.min' => 'Urutan FAQ tidak boleh negatif.',
        ]);

        $oldData = $faq->toArray();
        $updatePayload = [];

        if (array_key_exists('pertanyaan', $validated)) {
            $updatePayload['pertanyaan'] = trim($validated['pertanyaan']);
        }
        if (array_key_exists('jawaban', $validated)) {
            $updatePayload['jawaban'] = trim($validated['jawaban']);
        }
        if (array_key_exists('kategori', $validated)) {
            $updatePayload['kategori'] = $validated['kategori'] !== null && trim($validated['kategori']) !== ''
                ? trim($validated['kategori'])
                : null;
        }
        if (array_key_exists('urutan', $validated) && $validated['urutan'] !== null) {
            $updatePayload['urutan'] = (int) $validated['urutan'];
        }

        $faq->update($updatePayload);

        \App\Services\LogAktivitasService::log([
            'module' => 'FAQ',
            'action' => 'UPDATE',
            'severity' => 'info',
            'description' => "Admin BKPSDM memperbarui FAQ: '{$faq->pertanyaan}'",
            'subject_type' => \App\Models\Faq::class,
            'subject_id' => $faq->faq_id,
            'old_data' => $oldData,
            'new_data' => $faq->fresh()->toArray(),
        ]);

        return response()->json([
            'message' => 'FAQ berhasil diupdate',
            'data' => $faq->fresh()
        ]);
    }

    public function destroyFaq(string $id)
    {
        $faq = \App\Models\Faq::findOrFail($id);
        $oldData = $faq->toArray();
        $pertanyaan = $faq->pertanyaan;
        $faqId = $faq->faq_id;

        $faq->delete();

        \App\Services\LogAktivitasService::log([
            'module' => 'FAQ',
            'action' => 'DELETE',
            'severity' => 'warning',
            'description' => "Admin BKPSDM menghapus FAQ: '{$pertanyaan}'",
            'subject_type' => \App\Models\Faq::class,
            'subject_id' => $faqId,
            'old_data' => $oldData,
        ]);

        return response()->json([
            'message' => 'FAQ berhasil dihapus'
        ]);
    }
}
