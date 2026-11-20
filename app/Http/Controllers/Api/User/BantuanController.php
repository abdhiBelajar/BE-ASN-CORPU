<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Faq;
use App\Models\HelpTiket;

class BantuanController extends Controller
{
    public function faq()
    {
        $faqs = Faq::orderBy('urutan')->orderBy('faq_id')->get();

        return response()->json([
            'message' => 'Daftar FAQ berhasil diambil',
            'data' => $faqs
        ]);
    }

    public function submitTiket(Request $request)
    {
        $request->validate([
            'subjek' => 'required|string|max:200',
            'deskripsi' => 'required|string|min:10',
        ], [
            'subjek.required' => 'Jenis keluhan wajib dipilih.',
            'deskripsi.required' => 'Deskripsi keluhan wajib diisi.',
            'deskripsi.min' => 'Deskripsi keluhan minimal 10 karakter.',
        ]);

        $user = $request->user();

        // Menyimpan keluhan ke tabel help_tiket
        $tiket = HelpTiket::create([
            'pengguna_id' => $user->pengguna_id,
            'subjek' => trim($request->subjek),
            'deskripsi' => trim($request->deskripsi),
            'status' => 'terbuka',
        ]);

        return response()->json([
            'message' => 'Keluhan berhasil dikirim. Tim kami akan segera merespons.',
            'data' => $tiket
        ], 201);
    }
}
