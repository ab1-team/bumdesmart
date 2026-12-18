<?php

namespace App\Utils;

use App\Models\Account;
use App\Models\AkunLevel1;
use App\Models\ArusKas;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

class KeuanganUtil
{
    /**
     * Kode akun "Ikhtisar Laba Rugi Berjalan".
     * Tenant lama memakai 3.2.01.02, tenant baru memakai 3.2.02.01.
     */
    public const KODE_IKHTISAR_LABA_RUGI = ['3.2.01.02', '3.2.02.01'];

    public static function isIkhtisarLabaRugi(?string $kode): bool
    {
        return in_array((string) $kode, self::KODE_IKHTISAR_LABA_RUGI, true);
    }

    private static array $paymentTotalCache = [];

    public static function sumSaldo($account, $bulan = '00', $tahun = null): string
    {
        $balance = $account->balance ?? null;
        $tahun = $tahun ?? $balance?->tahun ?? date('Y');

        $saldoAwalDebit = (float) ($balance->debit_00 ?? 0);
        $saldoAwalKredit = (float) ($balance->kredit_00 ?? 0);
        $isKredit = $account->jenis_mutasi == 'kredit';

        if ($isKredit) {
            $saldo = $saldoAwalKredit - $saldoAwalDebit;
        } else {
            $saldo = $saldoAwalDebit - $saldoAwalKredit;
        }

        $bulanInt = ($bulan === '-' || $bulan === '' || $bulan === null) ? 12 : (int) $bulan;
        $bulanInt = max(0, min(12, $bulanInt));
        if ($bulanInt === 0) {
            return (string) $saldo;
        }

        $businessId = $account->business_id ?? auth()->user()?->business_id;

        // Mutasi dihitung langsung dari payments agar tidak terpengaruh kolom bulanan balances yang tidak sinkron.
        $totals = self::paymentTotalsForSaldo($businessId, (string) $tahun, $bulanInt);
        $debit = (float) ($totals['debit'][$account->kode] ?? 0);
        $kredit = (float) ($totals['kredit'][$account->kode] ?? 0);

        if ($isKredit) {
            $saldo += $kredit - $debit;
        } else {
            $saldo += $debit - $kredit;
        }

        return (string) $saldo;
    }

    private static function paymentTotalsForSaldo($businessId, string $tahun, int $bulanInt): array
    {
        $cacheKey = $businessId.'|'.$tahun.'|'.$bulanInt;
        if (isset(self::$paymentTotalCache[$cacheKey])) {
            return self::$paymentTotalCache[$cacheKey];
        }

        $base = Payment::where('business_id', $businessId)
            ->whereYear('tanggal_pembayaran', $tahun)
            ->whereMonth('tanggal_pembayaran', '<=', $bulanInt);

        $debit = (clone $base)
            ->whereNotNull('rekening_debit')
            ->selectRaw('rekening_debit as kode, SUM(total_harga) as total')
            ->groupBy('rekening_debit')
            ->pluck('total', 'kode')
            ->all();

        $kredit = (clone $base)
            ->whereNotNull('rekening_kredit')
            ->selectRaw('rekening_kredit as kode, SUM(total_harga) as total')
            ->groupBy('rekening_kredit')
            ->pluck('total', 'kode')
            ->all();

        return self::$paymentTotalCache[$cacheKey] = [
            'debit' => $debit,
            'kredit' => $kredit,
        ];
    }

    /**
     * Hitung mutasi debit/kredit buku besar sejak Januari s/d bulan sebelum bulan laporan.
     *
     * Dihitung langsung dari tabel payments (bukan kolom bulanan di balances) agar
     * laporan tetap benar walaupun kolom bulanan balances tidak sinkron.
     */
    public static function bukuBesarSaldoBulanLalu($businessId, string $kodeAkun, $tahun, $bulan): array
    {
        if ($bulan === '-' || $bulan === '' || $bulan === null) {
            return ['debit' => 0.0, 'kredit' => 0.0];
        }

        $base = Payment::where('business_id', $businessId)
            ->whereYear('tanggal_pembayaran', $tahun)
            ->whereMonth('tanggal_pembayaran', '<', (int) $bulan);

        return [
            'debit' => (float) (clone $base)->where('rekening_debit', $kodeAkun)->sum('total_harga'),
            'kredit' => (float) (clone $base)->where('rekening_kredit', $kodeAkun)->sum('total_harga'),
        ];
    }

    public static function saldoKas($tahun, $bulan): string
    {
        $accounts = Account::where([
            ['business_id', auth()->user()->business_id],
            ['kode', 'LIKE', '1.1.01.%'],
        ])->orWhere([
            ['business_id', auth()->user()->business_id],
            ['kode', 'LIKE', '1.1.02.%'],
        ])->with([
            'balance' => function ($query) use ($tahun) {
                $query->where('tahun', $tahun);
            },
        ])->get();

        $saldo = 0;
        foreach ($accounts as $account) {
            $saldo += self::sumSaldo($account, $bulan, $tahun);
        }

        return $saldo;
    }

    public static function saldoLabaRugi($tahun, $bulan = '00'): string
    {
        $labaRugi = self::labaRugi($tahun, $bulan);
        if (isset($labaRugi['groups'][3]['total_sd_ini'])) {
            return (string) $labaRugi['groups'][3]['total_sd_ini'];
        }

        return '0';
    }

    public static function labaRugi($tahun, $bulan = '00'): array
    {
        $business_id = auth()->user()->business_id;
        $bulanInt = ($bulan === '-' || $bulan === '' || $bulan === null) ? 12 : intval($bulan);

        $accounts = Account::where('business_id', $business_id)
            ->where(function ($q) {
                $q->where('kode', 'LIKE', '4.%')
                    ->orWhere('kode', 'LIKE', '5.%')
                    ->orWhere('kode', 'LIKE', '6.%')
                    ->orWhere('kode', 'LIKE', '7.%')
                    ->orWhere('kode', '1.1.03.01');
            })
            ->with(['balance' => function ($query) use ($tahun) {
                $query->where('tahun', $tahun);
            }])
            ->get()
            ->keyBy('kode');

        $getS = function ($kode, $bln) use ($accounts, $tahun) {
            $acc = $accounts->get($kode);
            if (!$acc) return 0;
            return (float)self::sumSaldo($acc, $bln, $tahun);
        };

        $getV = function ($kode) use ($getS, $bulanInt) {
            $sd_lalu = $getS($kode, $bulanInt - 1);
            $sd_ini = $getS($kode, $bulanInt);
            // sd_ini dihitung ulang sebagai sd_lalu + bulan_ini untuk konsistensi
            // karena ada akun khusus yang saldo bulan ini = saldo s.d bulan ini,
            // sehingga nilai sd_ini langsung dari DB tidak match dengan sd_lalu + bulan_ini.
            $ini = $sd_ini - $sd_lalu;
            return [
                'lalu' => $sd_lalu,
                'ini' => $ini,
                'sd' => $sd_lalu + $ini,
            ];
        };

        // --- 1. LABA KOTOR SECTION ---
        $vPenjualan = $getV('4.1.01.01');
        $vDiskonPenj = $getV('4.1.01.02');
        $vReturPenj = $getV('4.1.01.03');
        $vCashbackPenj = $getV('4.1.01.06');

        // Diskon/Retur/Cashback Penjualan: akun kredit, diposting di sisi debit â†’ sumSaldo sudah negatif.
        // Pakai penjumlahan (bukan pengurangan) agar tidak double-flip tanda.
        $penjualanBersih = [
            'lalu' => $vPenjualan['lalu'] + $vDiskonPenj['lalu'] + $vReturPenj['lalu'] + $vCashbackPenj['lalu'],
            'ini' => $vPenjualan['ini'] + $vDiskonPenj['ini'] + $vReturPenj['ini'] + $vCashbackPenj['ini'],
            'sd' => $vPenjualan['sd'] + $vDiskonPenj['sd'] + $vReturPenj['sd'] + $vCashbackPenj['sd'],
        ];

        // Hitung pembelian dari tabel payments (rekening_debit = '1.1.03.01')
        $debitPersediaan = function ($bulanEnd) use ($business_id, $tahun) {
            if ($bulanEnd <= 0) return 0;
            return (float) Payment::where('business_id', $business_id)
                ->where('rekening_debit', '1.1.03.01')
                ->whereYear('tanggal_pembayaran', $tahun)
                ->whereMonth('tanggal_pembayaran', '<=', $bulanEnd)
                ->sum('total_harga');
        };

        $pembelianSdLalu = $debitPersediaan($bulanInt - 1);
        $pembelianSdIni = $debitPersediaan($bulanInt);
        $pembelianIni = $pembelianSdIni - $pembelianSdLalu;

        $saldoSdBulanLalu = $getS('1.1.03.01', $bulanInt - 1);
        $saldoSdBulanIni = $getS('1.1.03.01', $bulanInt);
        $saldoAwal = $getS('1.1.03.01', 0);

        $vPersediaanAwal = [
            'lalu' => $saldoAwal,
            'ini' => $saldoSdBulanLalu,
            'sd' => $saldoAwal,
        ];

        $vPersediaanAkhir = [
            'lalu' => $saldoSdBulanLalu,
            'ini' => $saldoSdBulanIni,
            'sd' => $saldoSdBulanIni,
        ];

        $vPembelian = [
            'lalu' => $pembelianSdLalu,
            'ini' => $pembelianIni,
            'sd' => $pembelianSdIni,
        ];

        $vDiskonPemb = $getV('5.1.01.02');
        $vReturPemb = $getV('5.1.01.03');
        $vCashbackPemb = $getV('5.1.01.06');

        // Diskon/Retur/Cashback Pembelian disimpan sebagai beban (nilai negatif di balances).
        $pembelianBersih = [
            'lalu' => $vPembelian['lalu'] + $vDiskonPemb['lalu'] + $vReturPemb['lalu'] + $vCashbackPemb['lalu'],
            'ini' => $vPembelian['ini'] + $vDiskonPemb['ini'] + $vReturPemb['ini'] + $vCashbackPemb['ini'],
            'sd' => $vPembelian['sd'] + $vDiskonPemb['sd'] + $vReturPemb['sd'] + $vCashbackPemb['sd'],
        ];

        $totalPersediaan = [
            'lalu' => $vPersediaanAwal['lalu'] + $pembelianBersih['lalu'],
            'ini' => $vPersediaanAwal['ini'] + $pembelianBersih['ini'],
            'sd' => $vPersediaanAwal['sd'] + $pembelianBersih['sd'],
        ];

        $hpp = [
            'lalu' => $totalPersediaan['lalu'] - $vPersediaanAkhir['lalu'],
            'ini' => $totalPersediaan['ini'] - $vPersediaanAkhir['ini'],
            'sd' => $totalPersediaan['sd'] - $vPersediaanAkhir['sd'],
        ];

        $group1_kode = [
            ['kode' => '4.1.01.01', 'nama' => 'Penjualan', 'saldo_sd_lalu' => $vPenjualan['lalu'], 'saldo_bulan_ini' => $vPenjualan['ini'], 'saldo_sd_ini' => $vPenjualan['sd']],
            ['kode' => '4.1.01.02', 'nama' => 'Diskon Penjualan', 'saldo_sd_lalu' => $vDiskonPenj['lalu'], 'saldo_bulan_ini' => $vDiskonPenj['ini'], 'saldo_sd_ini' => $vDiskonPenj['sd']],
            ['kode' => '4.1.01.03', 'nama' => 'Retur Penjualan', 'saldo_sd_lalu' => $vReturPenj['lalu'], 'saldo_bulan_ini' => $vReturPenj['ini'], 'saldo_sd_ini' => $vReturPenj['sd']],
            ['kode' => '4.1.01.06', 'nama' => 'Cashback Penjualan', 'saldo_sd_lalu' => $vCashbackPenj['lalu'], 'saldo_bulan_ini' => $vCashbackPenj['ini'], 'saldo_sd_ini' => $vCashbackPenj['sd']],
            ['kode' => '', 'nama' => 'Penjualan Bersih', 'saldo_sd_lalu' => $penjualanBersih['lalu'], 'saldo_bulan_ini' => $penjualanBersih['ini'], 'saldo_sd_ini' => $penjualanBersih['sd'], 'is_bold' => true],
        ];

        $group2_kode = [
            ['kode' => '', 'nama' => 'Persediaan Awal', 'saldo_sd_lalu' => $vPersediaanAwal['lalu'], 'saldo_bulan_ini' => $vPersediaanAwal['ini'], 'saldo_sd_ini' => $vPersediaanAwal['sd']],
            ['kode' => '1.1.03.01', 'nama' => 'Pembelian', 'saldo_sd_lalu' => $vPembelian['lalu'], 'saldo_bulan_ini' => $vPembelian['ini'], 'saldo_sd_ini' => $vPembelian['sd']],
            ['kode' => '5.1.01.02', 'nama' => 'Diskon Pembelian', 'saldo_sd_lalu' => $vDiskonPemb['lalu'], 'saldo_bulan_ini' => $vDiskonPemb['ini'], 'saldo_sd_ini' => $vDiskonPemb['sd']],
            ['kode' => '5.1.01.03', 'nama' => 'Retur Pembelian', 'saldo_sd_lalu' => $vReturPemb['lalu'], 'saldo_bulan_ini' => $vReturPemb['ini'], 'saldo_sd_ini' => $vReturPemb['sd']],
            ['kode' => '5.1.01.06', 'nama' => 'Cashback Pembelian', 'saldo_sd_lalu' => $vCashbackPemb['lalu'], 'saldo_bulan_ini' => $vCashbackPemb['ini'], 'saldo_sd_ini' => $vCashbackPemb['sd']],
            ['kode' => '', 'nama' => 'Total Pembelian', 'saldo_sd_lalu' => $pembelianBersih['lalu'], 'saldo_bulan_ini' => $pembelianBersih['ini'], 'saldo_sd_ini' => $pembelianBersih['sd'], 'is_bold' => true],
            ['kode' => '', 'nama' => 'Total Persediaan', 'saldo_sd_lalu' => $totalPersediaan['lalu'], 'saldo_bulan_ini' => $totalPersediaan['ini'], 'saldo_sd_ini' => $totalPersediaan['sd'], 'is_bold' => true],
            ['kode' => '', 'nama' => 'Persediaan Akhir', 'saldo_sd_lalu' => $vPersediaanAkhir['lalu'], 'saldo_bulan_ini' => $vPersediaanAkhir['ini'], 'saldo_sd_ini' => $vPersediaanAkhir['sd']],
            // HPP = total kredit akun 1.1.03.01 dari balances (sumber: jurnal COGS Penjualan + Retur Pembelian).
            ['kode' => '', 'nama' => 'Harga Pokok Penjualan', 'saldo_sd_lalu' => $hpp['lalu'], 'saldo_bulan_ini' => $hpp['ini'], 'saldo_sd_ini' => $hpp['sd'], 'is_bold' => true],
        ];

        $group = [
            '1' => [
                'nama' => 'Pendapatan',
                'saldo_sd_lalu' => $penjualanBersih['lalu'],
                'saldo_bulan_ini' => $penjualanBersih['ini'],
                'saldo_sd_ini' => $penjualanBersih['sd'],
                'kode' => $group1_kode,
            ],
            '2' => [
                'nama' => 'Beban',
                'saldo_sd_lalu' => $hpp['lalu'],
                'saldo_bulan_ini' => $hpp['ini'],
                'saldo_sd_ini' => $hpp['sd'],
                'kode' => $group2_kode,
            ],
            '3' => [
                'nama' => 'Beban',
                'saldo_sd_lalu' => 0,
                'saldo_bulan_ini' => 0,
                'saldo_sd_ini' => 0,
                'kode' => [],
            ],
            '4' => [
                'nama' => 'Pajak',
                'saldo_sd_lalu' => 0,
                'saldo_bulan_ini' => 0,
                'saldo_sd_ini' => 0,
                'kode' => [],
            ],
        ];

        // --- 2. OTHER SECTIONS ---
        foreach ($accounts as $account) {
            $kode = $account->kode;
            $kode1 = explode('.', $kode)[0];
            $kode2 = explode('.', $kode)[1];
            
            if ($kode == '4.1.01.01' || $kode == '4.1.01.02' || $kode == '4.1.01.03' || $kode == '4.1.01.06' ||
                $kode == '5.1.01.01' || $kode == '5.1.01.02' || $kode == '5.1.01.03' || $kode == '5.1.01.04' ||
                $kode == '5.1.01.05' || $kode == '5.1.01.06' || $kode == '1.1.03.01') {
                continue;
            }

            $vals = $getV($kode);
            $saldoData = [
                'kode' => $kode,
                'nama' => $account->nama,
                'saldo_sd_lalu' => $vals['lalu'],
                'saldo_bulan_ini' => $vals['ini'],
                'saldo_sd_ini' => $vals['sd'],
            ];

            // Klasifikasi by jenis_mutasi: kredit = pendapatan, debit = beban.
            // 7.1 (Pendapatan Bunga) kredit â†’ income; 7.2/7.3 beban â†’ expense; 7.4 pajak.
            if ($kode1 == '7' && $kode2 == '4') { // Tax
                 $group['4']['kode'][] = $saldoData;
                 $group['4']['saldo_sd_lalu'] -= $vals['lalu'];
                 $group['4']['saldo_bulan_ini'] -= $vals['ini'];
                 $group['4']['saldo_sd_ini'] -= $vals['sd'];
            } elseif ($kode1 == '4' || ($kode1 == '7' && $account->jenis_mutasi == 'kredit')) { // Income
                 $group['1']['kode'][] = $saldoData;
                 $group['1']['saldo_sd_lalu'] += $vals['lalu'];
                 $group['1']['saldo_bulan_ini'] += $vals['ini'];
                 $group['1']['saldo_sd_ini'] += $vals['sd'];
            } elseif (in_array($kode1, ['5', '6', '7'])) { // Expenses
                 $group['3']['kode'][] = $saldoData;
                 $group['3']['saldo_sd_lalu'] -= $vals['lalu'];
                 $group['3']['saldo_bulan_ini'] -= $vals['ini'];
                 $group['3']['saldo_sd_ini'] -= $vals['sd'];
            }
        }

        // Calculate Totals and Labas
        $resGroup = [];
        
        // Pendapatan
        $resGroup[0] = $group['1'];
        $resGroup[0]['jumlah_sd_lalu'] = $group['1']['saldo_sd_lalu'];
        $resGroup[0]['jumlah_bulan_ini'] = $group['1']['saldo_bulan_ini'];
        $resGroup[0]['jumlah_sd_ini'] = $group['1']['saldo_sd_ini'];
        $resGroup[0]['total_sd_lalu'] = $group['1']['saldo_sd_lalu'];
        $resGroup[0]['total_bulan_ini'] = $group['1']['saldo_bulan_ini'];
        $resGroup[0]['total_sd_ini'] = $group['1']['saldo_sd_ini'];

        // Beban (HPP) -> LABA KOTOR
        $resGroup[1] = $group['2'];
        $resGroup[1]['jumlah_sd_lalu'] = $group['2']['saldo_sd_lalu'];
        $resGroup[1]['jumlah_bulan_ini'] = $group['2']['saldo_bulan_ini'];
        $resGroup[1]['jumlah_sd_ini'] = $group['2']['saldo_sd_ini'];
        $resGroup[1]['total_sd_lalu'] = $resGroup[0]['total_sd_lalu'] - $group['2']['saldo_sd_lalu'];
        $resGroup[1]['total_bulan_ini'] = $resGroup[0]['total_bulan_ini'] - $group['2']['saldo_bulan_ini'];
        $resGroup[1]['total_sd_ini'] = $resGroup[0]['total_sd_ini'] - $group['2']['saldo_sd_ini'];

        // Beban Lainnya -> LABA SEBELUM PAJAK
        $resGroup[2] = $group['3'];
        $resGroup[2]['jumlah_sd_lalu'] = $group['3']['saldo_sd_lalu'];
        $resGroup[2]['jumlah_bulan_ini'] = $group['3']['saldo_bulan_ini'];
        $resGroup[2]['jumlah_sd_ini'] = $group['3']['saldo_sd_ini'];
        $resGroup[2]['total_sd_lalu'] = $resGroup[1]['total_sd_lalu'] + $group['3']['saldo_sd_lalu'];
        $resGroup[2]['total_bulan_ini'] = $resGroup[1]['total_bulan_ini'] + $group['3']['saldo_bulan_ini'];
        $resGroup[2]['total_sd_ini'] = $resGroup[1]['total_sd_ini'] + $group['3']['saldo_sd_ini'];

        // Pajak -> LABA BERSIH
        $resGroup[3] = $group['4'];
        $resGroup[3]['jumlah_sd_lalu'] = $group['4']['saldo_sd_lalu'];
        $resGroup[3]['jumlah_bulan_ini'] = $group['4']['saldo_bulan_ini'];
        $resGroup[3]['jumlah_sd_ini'] = $group['4']['saldo_sd_ini'];
        $resGroup[3]['total_sd_lalu'] = $resGroup[2]['total_sd_lalu'] + $group['4']['saldo_sd_lalu'];
        $resGroup[3]['total_bulan_ini'] = $resGroup[2]['total_bulan_ini'] + $group['4']['saldo_bulan_ini'];
        $resGroup[3]['total_sd_ini'] = $resGroup[2]['total_sd_ini'] + $group['4']['saldo_sd_ini'];

        return [
            'groups' => $resGroup,
            'metrics' => [
                'margin_kotor' => $penjualanBersih['sd'] > 0 ? ($resGroup[1]['total_sd_ini'] / $penjualanBersih['sd']) * 100 : 0,
                'margin_bersih' => $penjualanBersih['sd'] > 0 ? ($resGroup[3]['total_sd_ini'] / $penjualanBersih['sd']) * 100 : 0,
            ],
        ];
    }

    public static function arusKas($tahun, $bulan)
    {
        $bulanPad = str_pad(intval($bulan), 2, '0', STR_PAD_LEFT);
        $tanggalMulai = $tahun.'-'.$bulanPad.'-01';
        $tanggalAkhir = date('Y-m-t', strtotime($tanggalMulai));
        $business_id = auth()->user()->business_id;

        $semuaArusKas = ArusKas::with('rekenings')->orderBy('id')->get()->keyBy('id');

        $leafNodes = $semuaArusKas->filter(fn ($a) => $a->rekenings->isNotEmpty());
        $semuaArusKas->each(fn ($a) => $a->total = 0);

        if ($leafNodes->isNotEmpty()) {
            $cases = 'CASE ';
            $bindings = [];

            foreach ($leafNodes as $arusKas) {
                $whens = $arusKas->rekenings->map(function ($r) use (&$bindings) {
                    $bindings[] = $r->rekening_debit;
                    $bindings[] = $r->rekening_kredit;

                    return '(rekening_debit LIKE ? AND rekening_kredit LIKE ?)';
                })->implode(' OR ');

                $cases .= "WHEN {$whens} THEN {$arusKas->id} ";
            }

            $cases .= 'END';

            $innerQuery = Payment::selectRaw("{$cases} as arus_kas_id, total_harga", $bindings)
                ->where('business_id', $business_id)
                ->whereRaw("{$cases} IS NOT NULL", $bindings)
                ->whereBetween('tanggal_pembayaran', [$tanggalMulai, $tanggalAkhir]);

            // DB::query â€” Payment model inject soft-delete `payments.deleted_at` on outer even after fromSub
            $totals = DB::query()
                ->fromSub($innerQuery, 'grouped')
                ->selectRaw('arus_kas_id, SUM(total_harga) as total')
                ->groupBy('arus_kas_id')
                ->pluck('total', 'arus_kas_id');

            foreach ($leafNodes as $id => $arusKas) {
                $arusKas->total = (float) ($totals->get($id) ?? 0);
            }
        }

        $visited = [];

        $aggregate = function ($node) use (&$aggregate, $semuaArusKas, &$visited) {
            if (isset($visited[$node->id])) {
                return;
            }
            $visited[$node->id] = true;

            $children = $semuaArusKas->filter(
                fn ($n) => $n->sub == $node->id
            );

            foreach ($children as $child) {
                $aggregate($child);
                $node->total += $child->total;
            }
        };

        $semuaArusKas->each(fn ($node) => $aggregate($node));

        $result = collect();
        $curSection = null;
        $curGroup = null;

        foreach ($semuaArusKas->sortBy('id') as $node) {
            // Main headers: Node 1 (Saldo Awal), Node 2 (Operasi), Node 47 (Investasi), Node 60 (Pendanaan)
            $isHeader = $node->sub == 0 && in_array((int) $node->super_sub, [1, 2, 5, 8]);
            // Subheaders: Group headers like Penerimaan Operasi (3), Pengeluaran Operasi (4), etc.
            $isSubHeader = $node->sub == 0 && in_array((int) $node->super_sub, [3, 4, 6, 7, 9, 10]);
            // Leaf items: Items under a subheader
            $isLeaf = $node->sub > 0 || $node->rekenings->isNotEmpty();

            if ($isHeader) {
                if ($curGroup !== null && $curSection !== null) {
                    $curSection['groups']->push($curGroup);
                    $curGroup = null;
                }
                if ($curSection !== null) {
                    $result->push($curSection);
                }
                $curSection = ['header' => $node, 'groups' => collect()];
            } elseif ($isSubHeader) {
                if ($curGroup !== null && $curSection !== null) {
                    $curSection['groups']->push($curGroup);
                }
                if ($curSection === null) {
                    $curSection = ['header' => null, 'groups' => collect()];
                }
                $curGroup = ['subheader' => $node, 'items' => collect()];
            } elseif ($isLeaf) {
                if ($curGroup === null) {
                    $curGroup = ['subheader' => null, 'items' => collect()];
                }
                $curGroup['items']->push($node);
            }
        }

        if ($curGroup !== null && $curSection !== null) {
            $curSection['groups']->push($curGroup);
        }
        if ($curSection !== null) {
            $result->push($curSection);
        }

        return $result;
    }
}

