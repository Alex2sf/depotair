<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CashTransactionRequest;
use App\Http\Requests\Api\CloseShiftRequest;
use App\Models\CashBalance;
use App\Models\CashTransaction;
use App\Models\Order;
use Illuminate\Http\Request;           // INI YANG KAMU LUPA!!!
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Requests\Api\DepositToMainRequest; 

class CashController extends Controller
{
    // 1. Catat transaksi manual (modal awal, beli plastik, dll)
    public function store(CashTransactionRequest $request)
    {
        $user    = $request->user();
        $isKasir = strtolower((string) $user->role) === 'kasir';
        $type    = $request->type;
        $amount  = $request->amount;

        return DB::transaction(function () use ($request, $user, $isKasir, $type, $amount) {

            // CARI SALDO KASIR SEKARANG (lockForUpdate untuk cegah race condition)
            $saldoKasirSekarang = CashBalance::where('type', CashBalance::CASHIER)->lockForUpdate()->firstOrFail()->balance;

            // VALIDASI KHUSUS EXPENSE
            if ($type === CashTransaction::TYPE_EXPENSE) {
                if ($amount > $saldoKasirSekarang) {
                    $msg = $isKasir
                        ? 'Gagal! Nominal melebihi saldo laci kasir.'
                        : "Gagal! Saldo kasir tidak cukup.\nSaldo saat ini: Rp " . number_format($saldoKasirSekarang, 0, ',', '.') .
                          "\nDiminta keluar: Rp " . number_format($amount, 0, ',', '.');
                    return response()->json([
                        'success' => false,
                        'message' => $msg,
                    ], 400);
                }
            }

            // LANJUT PROSES SEPERTI BIASA
            if ($type === CashTransaction::TYPE_DEPOSIT) {
                // Uang masuk manual hanya menambah laci. Kas Besar tidak disentuh;
                // perpindahan laci <-> Kas Besar hanya lewat Setor ke Kas Besar.
                CashBalance::where('type', CashBalance::CASHIER)->increment('balance', $amount);
            } else {
                // EXPENSE — PASTI AMAN KARENA SUDAH DICEK DI ATAS
                CashBalance::where('type', CashBalance::CASHIER)->decrement('balance', $amount);
            }

            CashTransaction::create([
                'type'        => $type,
                'cash_type'   => 'CASHIER',
                'amount'      => $amount,
                'description' => $request->description,
                'recorded_by' => $user->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Transaksi kas berhasil dicatat',
                'saldo_sekarang' => $isKasir ? null : (int) CashBalance::where('type', CashBalance::CASHIER)->first()->balance,
            ]);
        });
    }

    public function depositToMain(Request $request)
    {
        $request->validate([
            'amount'        => 'required|integer|min:1',
            'on_behalf_of'  => 'nullable|exists:users,id',
            'notes'         => 'nullable|string|max:200',
            'proof_image'   => 'nullable|image|mimes:jpeg,jpg,png,webp|max:10240',
        ]);

        $user         = $request->user();
        $isKasir      = strtolower((string) $user->role) === 'kasir';

        // GEMBOK SHIFT: Cegah setor jika shift kasir sebelumnya belum ditutup
        if (in_array($user->role, ['kasir', 'admin'])) {
            $activeShift = \App\Models\CashierShift::where('status', 'OPEN')->latest('id')->first();
            if ($activeShift && $activeShift->user_id !== $user->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Laci kasir terkunci! Kasir sebelumnya (' . ($activeShift->user?->name ?? 'Kasir Lain') . ') belum menutup shift. Harap lakukan serah terima shift terlebih dahulu.',
                ], 403);
            }
        }

        $amount       = $request->amount;
        $recordedBy   = $user->id;
        $onBehalfOf   = $request->on_behalf_of ?? $recordedBy;

        // Simpan foto bukti jika ada
        $proofImagePath = null;
        if ($request->hasFile('proof_image')) {
            try {
                $proofImagePath = $request->file('proof_image')->store('deposits', 'public');
            } catch (\Exception $e) {
                // Fallback jika storage link atau permission error
                $targetFolder = public_path('deposits');
                if (!file_exists($targetFolder)) {
                    @mkdir($targetFolder, 0755, true);
                }
                $filename = 'deposit_' . time() . '_' . uniqid() . '.' . $request->file('proof_image')->getClientOriginalExtension();
                $request->file('proof_image')->move($targetFolder, $filename);
                $proofImagePath = 'deposits/' . $filename;
            }
        }

        return DB::transaction(function () use ($amount, $recordedBy, $onBehalfOf, $proofImagePath, $request, $isKasir) {
            CashBalance::firstOrCreate(
                ['type' => CashBalance::CASHIER],
                ['balance' => 0]
            );
            $cashier = CashBalance::where('type', CashBalance::CASHIER)->lockForUpdate()->firstOrFail();

            if ($amount > $cashier->balance) {
                $msg = $isKasir
                    ? 'Saldo laci kasir tidak mencukupi untuk nominal setoran ini.'
                    : 'Saldo kasir tidak cukup! Saldo saat ini: Rp ' . number_format($cashier->balance, 0, ',', '.');
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                ], 400);
            }

            CashBalance::firstOrCreate(
                ['type' => CashBalance::MAIN],
                ['balance' => 0]
            );
            $main = CashBalance::where('type', CashBalance::MAIN)->lockForUpdate()->firstOrFail();

            $cashier->decrement('balance', $amount);
            $main->increment('balance', $amount);

            $userName = \App\Models\User::find($onBehalfOf)?->name ?? 'Unknown';
            $noteDesc = $request->notes ? " ({$request->notes})" : "";

            $transaction = CashTransaction::create([
                'type'         => CashTransaction::TYPE_DEPOSIT,
                'cash_type'    => 'CASHIER',
                'amount'       => $amount,
                'description'  => "Setor ke kas besar atas nama {$userName}{$noteDesc}",
                'proof_image'  => $proofImagePath,
                'recorded_by'  => $recordedBy,
                'on_behalf_of' => $onBehalfOf,
            ]);

            return response()->json([
                'success' => true,
                'message' => "Berhasil setor Rp " . number_format($amount, 0, ',', '.') . " atas nama {$userName}!",
                'data'    => [
                    'saldo_kasir'     => $isKasir ? null : (int) $cashier->fresh()->balance,
                    'saldo_kas_besar' => $isKasir ? null : (int) $main->fresh()->balance,
                    'proof_image_url' => $transaction->proof_image_url,
                ],
            ]);
        });
    }
    // 3. Dashboard kas (khusus owner & admin) - DENGAN PEMASUKAN PER PAYMENT TYPE + DATE RANGE
    public function dashboard(Request $request)
    {
        $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date'   => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);

        $user = request()->user();
        if (!in_array($user->role, ['owner', 'admin','kasir'])) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak'], 403);
        }

        $startDate = $request->start_date ? Carbon::parse($request->start_date)->startOfDay() : Carbon::today()->startOfDay();
        $endDate = $request->end_date ? Carbon::parse($request->end_date)->endOfDay() : Carbon::today()->endOfDay();

        $cashier = CashBalance::where('type', 'CASHIER')->first()->balance;
        $main    = CashBalance::where('type', 'MAIN')->first()->balance;

        $todayTransactions = CashTransaction::with('recordedBy:id,name')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->orderByDesc('created_at')
            ->take(20)
            ->get();

        // PEMASUKAN PER PAYMENT TYPE DARI ORDER (HANYA STATUS COMPLETE AGAR KONSISTEN DENGAN FILAMENT)
        $pemasukanOrders = Order::whereBetween('created_at', [$startDate, $endDate])
            ->where('status', 'COMPLETE')
            ->select([
                'payment_type',
                DB::raw('SUM(total_amount) as total_pemasukan')
            ])
            ->groupBy('payment_type')
            ->get()
            ->keyBy('payment_type')
            ->map(fn($item) => (int) $item->total_pemasukan);

        $pendingTotal = (int) Order::whereBetween('created_at', [$startDate, $endDate])
            ->whereIn('status', ['READY', 'ON_DELIVERY'])
            ->sum('total_amount');

        $pemasukan = [
            'TUNAI'    => $pemasukanOrders['TUNAI'] ?? 0,
            'QRIS'     => $pemasukanOrders['QRIS'] ?? 0,
            'TRANSFER' => $pemasukanOrders['TRANSFER'] ?? 0,
            'CORPORATE'=> $pemasukanOrders['CORPORATE'] ?? 0,
        ];

        $isKasir = strtolower((string) $user->role) === 'kasir';

        return response()->json([
            'success' => true,
            'kas_kasir'               => $isKasir ? null : (int) $cashier,
            'kas_besar'               => $isKasir ? null : (int) $main,
            'current_drawer_balance'  => $isKasir ? null : (int) $cashier,
            'current_owner_balance'   => $isKasir ? null : (int) $main,
            'total_kas'               => $isKasir ? null : (int) ($cashier + $main),
            'pending_total'           => $pendingTotal,
            'riwayat'   => $todayTransactions->map(function ($t) {
                $isSetor = $t->type === 'DEPOSIT' && str_contains(strtolower((string) $t->description), 'setor');

                return [
                    'waktu'       => $t->created_at->format('H:i'),
                    'tipe'        => $isSetor ? 'Setor Kas' : ($t->type === 'DEPOSIT' ? 'Masuk' : 'Keluar'),
                    'jumlah'      => (int) $t->amount,
                    'keterangan'  => $t->description,
                    'oleh'        => $t->recordedBy?->name ?? 'Sistem',
                ];
            }),
            'pemasukan' => $pemasukan,  // INI YANG BARU!!! PEMASUKAN PER TYPE
            'range' => [
                'start' => $startDate->format('Y-m-d'),
                'end'   => $endDate->format('Y-m-d'),
            ],
        ]);
    }
    // LIST USERS UNTUK DROPDOWN "SETOR ATAS NAMA"
    public function listCashiers()
    {
        // Return semua user untuk dipilih
        $users = \App\Models\User::select('id', 'name', 'role')->get();

        return response()->json([
            'success' => true,
            'data'    => $users
        ]);
    }
}