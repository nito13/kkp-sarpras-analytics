<?php

namespace App\Services;

use App\Http\Controllers\Api\MaintenanceController;
use App\Models\StandarBidang;
use App\Models\StandarItem;
use App\Models\StandarRekap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StandarSarprasService
{
    public const DATASET_SYNC_KEY = 'standar_per_satdik_ket_20261214_v1';
    private static bool $syncChecked = false;

    public function formatNumber($v): int|float
    {
        $f = (float) $v;
        $i = (int) round($f);
        return abs($f - $i) < 0.0001 ? $i : round($f, 2);
    }

    /**
     * Normalisasi entri realisasi 1 kampus menjadi rincian kondisi {b, rr, rb, jml} + catatan kampus opsional {ket}.
     * Kompatibel penuh dengan format angka lama (mis. 15) maupun objek {b, rr, rb, jml, ket}.
     */
    public function normalizeCampusBreakdown(mixed $entry, ?string $fallbackKondisi = null): array
    {
        $kond = strtoupper(trim((string) ($fallbackKondisi ?? '')));

        if (is_array($entry)) {
            $hasExplicitBreakdown = array_key_exists('b', $entry)
                || array_key_exists('B', $entry)
                || array_key_exists('rr', $entry)
                || array_key_exists('RR', $entry)
                || array_key_exists('rb', $entry)
                || array_key_exists('RB', $entry);

            $ket = trim((string) ($entry['ket'] ?? ($entry['keterangan'] ?? '')));

            if (!$hasExplicitBreakdown && isset($entry['jml'])) {
                $base = $this->normalizeCampusBreakdown((float) $entry['jml'], $kond);
                if ($ket !== '') {
                    $base['ket'] = $ket;
                }
                return $base;
            }

            $b = max(0.0, (float) ($entry['b'] ?? ($entry['B'] ?? 0)));
            $rr = max(0.0, (float) ($entry['rr'] ?? ($entry['RR'] ?? 0)));
            $rb = max(0.0, (float) ($entry['rb'] ?? ($entry['RB'] ?? 0)));
            $sum = $b + $rr + $rb;

            $out = [
                'b' => $this->formatNumber($b),
                'rr' => $this->formatNumber($rr),
                'rb' => $this->formatNumber($rb),
                'jml' => $this->formatNumber($sum),
            ];
            if ($ket !== '') {
                $out['ket'] = $ket;
            }
            return $out;
        }

        $rawJml = max(0.0, (float) $entry);
        $fmtJml = $this->formatNumber($rawJml);
        if ($rawJml <= 0) {
            return ['b' => 0, 'rr' => 0, 'rb' => 0, 'jml' => 0];
        }
        if ($kond === 'RR') {
            return ['b' => 0, 'rr' => $fmtJml, 'rb' => 0, 'jml' => $fmtJml];
        }
        if ($kond === 'RB') {
            return ['b' => 0, 'rr' => 0, 'rb' => $fmtJml, 'jml' => $fmtJml];
        }
        return ['b' => $fmtJml, 'rr' => 0, 'rb' => 0, 'jml' => $fmtJml];
    }

    /**
     * Gabungkan input payload (realDetail / ketMap / real / realB-RR-RB / realVol) ke peta realisasi_json
     * sekaligus menjaga catatan per Politeknik/Satdik (ket) agar tidak saling menimpa antar kampus.
     */
    public function mergeRealisasiFromInput(
        array $input,
        array $existingRawMap = [],
        ?string $fallbackKondisi = null,
        ?bool &$changed = null,
        bool $preserveExistingKetWhenBlank = false
    ): array {
        $changed = false;
        $normalized = [];
        foreach ($existingRawMap as $sid => $val) {
            if ($sid !== '') {
                $normalized[(string) $sid] = $this->normalizeCampusBreakdown($val, $fallbackKondisi);
            }
        }

        if (isset($input['realDetail']) && is_array($input['realDetail'])) {
            foreach ($input['realDetail'] as $sid => $det) {
                if ($sid === '') {
                    continue;
                }
                $key = (string) $sid;
                $prevKet = $normalized[$key]['ket'] ?? '';
                $nextDet = $this->normalizeCampusBreakdown($det, $fallbackKondisi);

                $hasExplicitKetKey = is_array($det) && (array_key_exists('ket', $det) || array_key_exists('keterangan', $det));
                if ($hasExplicitKetKey) {
                    $inKet = trim((string) ($det['ket'] ?? ($det['keterangan'] ?? '')));
                    if ($inKet !== '') {
                        $nextDet['ket'] = $inKet;
                    } elseif ($preserveExistingKetWhenBlank && $prevKet !== '') {
                        $nextDet['ket'] = $prevKet;
                    } else {
                        unset($nextDet['ket']);
                    }
                } elseif ($prevKet !== '') {
                    $nextDet['ket'] = $prevKet;
                }

                $normalized[$key] = $nextDet;
                $changed = true;
            }
        } elseif (isset($input['real']) && is_array($input['real'])) {
            foreach ($input['real'] as $sid => $val) {
                if ($sid === '') {
                    continue;
                }
                $key = (string) $sid;
                $prevKet = $normalized[$key]['ket'] ?? '';
                if (is_array($val)) {
                    $nextDet = $this->normalizeCampusBreakdown($val, $fallbackKondisi);
                    if (empty($nextDet['ket']) && $prevKet !== '' && !array_key_exists('ket', $val)) {
                        $nextDet['ket'] = $prevKet;
                    }
                    $normalized[$key] = $nextDet;
                } else {
                    $numVal = $this->formatNumber(max(0.0, (float) $val));
                    if (isset($normalized[$key]) && (float) $normalized[$key]['jml'] === (float) $numVal) {
                        // Pertahankan rincian B/RR/RB & catatan kampus yang sudah tersimpan jika total JML sama
                    } else {
                        $nextDet = $this->normalizeCampusBreakdown($numVal, $fallbackKondisi);
                        if ($prevKet !== '') {
                            $nextDet['ket'] = $prevKet;
                        }
                        $normalized[$key] = $nextDet;
                    }
                }
                $changed = true;
            }
        }

        // Dukungan ketMap eksplisit: ['poltek-kp-bitung' => 'Catatan Bitung', ...]
        if (isset($input['ketMap']) && is_array($input['ketMap'])) {
            foreach ($input['ketMap'] as $sid => $noteVal) {
                if ($sid === '') {
                    continue;
                }
                $key = (string) $sid;
                if (!isset($normalized[$key])) {
                    $normalized[$key] = ['b' => 0, 'rr' => 0, 'rb' => 0, 'jml' => 0];
                }
                $cleanNote = trim((string) ($noteVal ?? ''));
                if ($cleanNote !== '') {
                    $normalized[$key]['ket'] = $cleanNote;
                } elseif (!$preserveExistingKetWhenBlank) {
                    unset($normalized[$key]['ket']);
                }
                $changed = true;
            }
        }

        $singleSid = trim((string) ($input['realSatdikId'] ?? ($input['satdikId'] ?? '')));
        if ($singleSid !== '' && !isset($input['realDetail']) && !isset($input['real'])) {
            $prevKet = $normalized[$singleSid]['ket'] ?? '';
            if (isset($input['realB']) || isset($input['realRR']) || isset($input['realRB'])) {
                $nextDet = $this->normalizeCampusBreakdown([
                    'b' => $input['realB'] ?? 0,
                    'rr' => $input['realRR'] ?? 0,
                    'rb' => $input['realRB'] ?? 0,
                ], $fallbackKondisi);
                if ($prevKet !== '') {
                    $nextDet['ket'] = $prevKet;
                }
                $normalized[$singleSid] = $nextDet;
                $changed = true;
            } elseif (isset($input['realVol']) && $input['realVol'] !== '') {
                $nextDet = $this->normalizeCampusBreakdown((float) $input['realVol'], $fallbackKondisi);
                if ($prevKet !== '') {
                    $nextDet['ket'] = $prevKet;
                }
                $normalized[$singleSid] = $nextDet;
                $changed = true;
            }
        }

        if ($singleSid !== '' && array_key_exists('realKet', $input)) {
            if (!isset($normalized[$singleSid])) {
                $normalized[$singleSid] = ['b' => 0, 'rr' => 0, 'rb' => 0, 'jml' => 0];
            }
            $rk = trim((string) ($input['realKet'] ?? ''));
            if ($rk !== '') {
                $normalized[$singleSid]['ket'] = $rk;
            } elseif (!$preserveExistingKetWhenBlank) {
                unset($normalized[$singleSid]['ket']);
            }
            $changed = true;
        }

        return $normalized;
    }

    /**
     * Tentukan ringkasan kode kondisi dominan dari peta realDetail jika kondisi eksplisit kosong.
     */
    public function deriveDominantKondisi(array $realDetailMap, ?string $explicitKondisi = null): ?string
    {
        $totalB = 0.0;
        $totalRR = 0.0;
        $totalRB = 0.0;
        foreach ($realDetailMap as $det) {
            if (!is_array($det)) {
                continue;
            }
            $totalB += (float) ($det['b'] ?? 0);
            $totalRR += (float) ($det['rr'] ?? 0);
            $totalRB += (float) ($det['rb'] ?? 0);
        }

        if ($totalRB > 0 && $totalB <= 0 && $totalRR <= 0) {
            return 'RB';
        }
        if ($totalRR > 0 && $totalB <= 0 && $totalRB <= 0) {
            return 'RR';
        }
        if ($totalRB > 0) {
            return 'RB';
        }
        if ($totalRR > 0) {
            return 'RR';
        }
        if ($totalB > 0) {
            return 'B';
        }

        return $explicitKondisi;
    }

    public function formatItem(StandarItem $r): array
    {
        $rawMap = !empty($r->realisasi_json) ? (json_decode($r->realisasi_json, true) ?: []) : [];
        $realTotals = [];
        $realDetail = [];
        $ketMap = [];

        foreach ($rawMap as $sid => $entry) {
            $det = $this->normalizeCampusBreakdown($entry, $r->kondisi);
            $sKey = (string) $sid;
            $realTotals[$sKey] = $det['jml'];
            $realDetail[$sKey] = $det;
            if (!empty($det['ket'])) {
                $ketMap[$sKey] = $det['ket'];
            }
        }

        $globalKet = !empty($r->keterangan) ? trim((string) $r->keterangan) : '';
        if ($globalKet !== '' && empty($ketMap)) {
            if (count($realTotals) === 1) {
                $onlySid = (string) array_key_first($realTotals);
                $realDetail[$onlySid]['ket'] = $globalKet;
                $ketMap[$onlySid] = $globalKet;
                $globalKet = '';
            } elseif (preg_match('/\b(MP AUP|Poltek AUP)\b/i', $globalKet) && isset($realDetail['poltek-aup'])) {
                $realDetail['poltek-aup']['ket'] = $globalKet;
                $ketMap['poltek-aup'] = $globalKet;
                $globalKet = '';
            }
        }

        $obj = [
            'id' => $r->id,
            'bidangId' => $r->bidang_id,
            'sec' => $r->sec,
            'subSec' => $r->sub_sec ?? '',
            'grpCode' => $r->grp_code ?? '',
            'grpName' => $r->grp_name,
            'subGrp' => $r->sub_grp ?? '',
            'no' => $r->item_no ?? '',
            'nama' => $r->nama,
            'stdVol' => $this->formatNumber($r->std_vol),
            'satuan' => $r->satuan ?? 'Unit',
            'real' => $realTotals,
            'realDetail' => $realDetail,
            'ketMap' => $ketMap,
        ];

        if (!empty($r->kondisi)) {
            $obj['kondisi'] = $r->kondisi;
        }
        if ($globalKet !== '') {
            $obj['ket'] = $globalKet;
        }

        return $obj;
    }

    public function formatBidang(StandarBidang $b): array
    {
        return [
            'id' => $b->id,
            'code' => $b->code,
            'sheetName' => $b->sheet_name,
            'nama' => $b->nama,
            'categoryId' => $b->category_id ?? '',
            'prodi' => !empty($b->prodi_json) ? (json_decode($b->prodi_json, true) ?: []) : [],
            'satdikIds' => !empty($b->satdik_ids_json) ? (json_decode($b->satdik_ids_json, true) ?: []) : [],
            'prasaranaCount' => (int) $b->prasarana_count,
            'saranaCount' => (int) $b->sarana_count,
            'totalItems' => (int) $b->total_items,
            'groupNotes' => !empty($b->group_notes_json) ? (json_decode($b->group_notes_json, true) ?: []) : [],
        ];
    }

    public function formatRekap(StandarRekap $r): array
    {
        return [
            'id' => $r->id,
            'bidangId' => $r->bidang_id,
            'satdikId' => $r->satdik_id,
            'prasaranaTotal' => (int) $r->prasarana_total,
            'prasaranaTerpenuhi' => (int) $r->prasarana_terpenuhi,
            'prasaranaSebagian' => (int) $r->prasarana_sebagian,
            'prasaranaKosong' => (int) $r->prasarana_kosong,
            'saranaTotal' => (int) $r->sarana_total,
            'saranaTerpenuhi' => (int) $r->sarana_terpenuhi,
            'saranaSebagian' => (int) $r->sarana_sebagian,
            'saranaKosong' => (int) $r->sarana_kosong,
            'totalItems' => (int) $r->total_items,
            'totalTerpenuhi' => (int) $r->total_terpenuhi,
            'totalSebagian' => (int) $r->total_sebagian,
            'totalKosong' => (int) $r->total_kosong,
            'persenPrasarana' => (float) $r->persen_prasarana,
            'persenSarana' => (float) $r->persen_sarana,
            'persenTotal' => (float) $r->persen_total,
            'stdVolSum' => $this->formatNumber($r->std_vol_sum),
            'realVolSum' => $this->formatNumber($r->real_vol_sum),
        ];
    }

    public function recalculateRekap(string $bidangId): array
    {
        $bidang = StandarBidang::find($bidangId);
        if (!$bidang) {
            return ['bidang' => null, 'rekap' => []];
        }

        $satdikIds = !empty($bidang->satdik_ids_json) ? (json_decode($bidang->satdik_ids_json, true) ?: []) : [];
        $codePrefix = $bidang->code ?? 'STD';

        $items = StandarItem::where('bidang_id', $bidangId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $pTotBidang = 0;
        $sTotBidang = 0;
        foreach ($items as $it) {
            if ($it->sec === 'A') {
                $pTotBidang++;
            } else {
                $sTotBidang++;
            }
        }
        $totalItemsBidang = $items->count();

        $bidang->update([
            'prasarana_count' => $pTotBidang,
            'sarana_count' => $sTotBidang,
            'total_items' => $totalItemsBidang,
        ]);

        $updatedRekap = [];
        foreach ($satdikIds as $sid) {
            $pTot = $pFull = $pPart = $pZero = 0;
            $sTot = $sFull = $sPart = $sZero = 0;
            $pScoreSum = 0.0;
            $sScoreSum = 0.0;
            $stdVolSum = 0.0;
            $realVolSum = 0.0;

            foreach ($items as $it) {
                $sv = (float) ($it->std_vol ?? 0);
                $realMap = !empty($it->realisasi_json) ? (json_decode($it->realisasi_json, true) ?: []) : [];
                $det = isset($realMap[$sid])
                    ? $this->normalizeCampusBreakdown($realMap[$sid], $it->kondisi)
                    : ['b' => 0, 'rr' => 0, 'rb' => 0, 'jml' => 0];
                // Sesuai kebijakan KKP: JML = B + RR + RB (Rusak Berat tetap dihitung memenuhi kuantitas)
                $rv = (float) ($det['jml'] ?? 0);

                $stdVolSum += $sv;
                $realVolSum += $rv;
                $ratioItem = ($sv <= 0 && $rv > 0) ? 1.0 : (($sv > 0) ? min(1.0, $rv / $sv) : 0.0);

                if ($it->sec === 'A') {
                    $pTot++;
                    $pScoreSum += $ratioItem;
                    if ($sv > 0 && $rv >= $sv) {
                        $pFull++;
                    } elseif ($rv > 0) {
                        $pPart++;
                    } else {
                        $pZero++;
                    }
                } else {
                    $sTot++;
                    $sScoreSum += $ratioItem;
                    if ($sv > 0 && $rv >= $sv) {
                        $sFull++;
                    } elseif ($rv > 0) {
                        $sPart++;
                    } else {
                        $sZero++;
                    }
                }
            }

            $totItems = $pTot + $sTot;
            $totFull = $pFull + $sFull;
            $totPart = $pPart + $sPart;
            $totZero = $pZero + $sZero;

            $persenP = $pTot > 0 ? round(($pScoreSum / $pTot) * 100, 1) : 0.0;
            $persenS = $sTot > 0 ? round(($sScoreSum / $sTot) * 100, 1) : 0.0;
            $persenAll = $totItems > 0 ? round((($pScoreSum + $sScoreSum) / $totItems) * 100, 1) : 0.0;

            $rekapId = $codePrefix . '-' . $sid;
            $existing = StandarRekap::where('bidang_id', $bidangId)
                ->where('satdik_id', $sid)
                ->first();

            $values = [
                'prasarana_total' => $pTot,
                'prasarana_terpenuhi' => $pFull,
                'prasarana_sebagian' => $pPart,
                'prasarana_kosong' => $pZero,
                'sarana_total' => $sTot,
                'sarana_terpenuhi' => $sFull,
                'sarana_sebagian' => $sPart,
                'sarana_kosong' => $sZero,
                'total_items' => $totItems,
                'total_terpenuhi' => $totFull,
                'total_sebagian' => $totPart,
                'total_kosong' => $totZero,
                'persen_prasarana' => $persenP,
                'persen_sarana' => $persenS,
                'persen_total' => $persenAll,
                'std_vol_sum' => $stdVolSum,
                'real_vol_sum' => $realVolSum,
            ];

            if ($existing) {
                $existing->update($values);
                $rekapModel = $existing->fresh();
            } else {
                $rekapModel = StandarRekap::create(array_merge([
                    'id' => $rekapId,
                    'bidang_id' => $bidangId,
                    'satdik_id' => $sid,
                ], $values));
            }

            $updatedRekap[] = $this->formatRekap($rekapModel);
        }

        return [
            'bidang' => $this->formatBidang($bidang->fresh()),
            'rekap' => $updatedRekap,
        ];
    }

    /**
     * Sinkronisasi otomatis satu kali (idempotent) pembaruan dataset 14. KONSERVASI (AK-KP Wakatobi)
     * ke database aktif (TiDB Cloud di Vercel maupun MySQL lokal) tanpa menimpa edit user selanjutnya.
     */
    public function ensureLatestDatasetSync(): void
    {
        if (self::$syncChecked) {
            return;
        }
        self::$syncChecked = true;

        try {
            if (
                !Schema::hasTable('standar_bidang')
                || !Schema::hasTable('standar_item')
                || !Schema::hasTable('standar_rekap')
                || !Schema::hasTable('satdik')
            ) {
                return;
            }

            if (!DB::table('satdik')->where('id', 'akkp-wakatobi')->exists()) {
                return;
            }

            MaintenanceController::ensureTableExists();
            $alreadySynced = DB::table('system_settings')
                ->where('setting_key', self::DATASET_SYNC_KEY)
                ->exists();
            if ($alreadySynced) {
                return;
            }

            $file = database_path('data/standar_data.json');
            if (!file_exists($file)) {
                return;
            }

            $standar = json_decode((string) file_get_contents($file), true);
            if (!is_array($standar)) {
                return;
            }

            $targetBidangId = 'konservasi_ekowisata';
            $ksvBidang = null;
            $ksvOrder = 12;
            foreach (($standar['bidang'] ?? []) as $idx => $b) {
                if (($b['id'] ?? '') === $targetBidangId) {
                    $ksvBidang = $b;
                    $ksvOrder = $idx + 1;
                    break;
                }
            }
            if (!$ksvBidang) {
                return;
            }

            $ksvRekapList = array_values(array_filter(
                $standar['rekap'] ?? [],
                fn ($r) => ($r['bidangId'] ?? '') === $targetBidangId
            ));
            $ksvItems = array_values(array_filter(
                $standar['items'] ?? [],
                fn ($it) => ($it['bidangId'] ?? '') === $targetBidangId
            ));
            if (empty($ksvItems)) {
                return;
            }

            $meta = $standar['meta'] ?? [];

            DB::transaction(function () use ($targetBidangId, $ksvBidang, $ksvOrder, $ksvRekapList, $ksvItems, $meta) {
                DB::table('standar_bidang')->updateOrInsert(
                    ['id' => $targetBidangId],
                    [
                        'code' => $ksvBidang['code'] ?? 'KSV',
                        'sheet_name' => $ksvBidang['sheetName'] ?? '14. KONSERVASI',
                        'nama' => $ksvBidang['nama'] ?? 'Konservasi & Ekowisata Bahari',
                        'category_id' => $ksvBidang['categoryId'] ?? 'kelautan_konservasi',
                        'prodi_json' => json_encode($ksvBidang['prodi'] ?? [], JSON_UNESCAPED_UNICODE),
                        'satdik_ids_json' => json_encode($ksvBidang['satdikIds'] ?? ['akkp-wakatobi'], JSON_UNESCAPED_UNICODE),
                        'prasarana_count' => $ksvBidang['prasaranaCount'] ?? 0,
                        'sarana_count' => $ksvBidang['saranaCount'] ?? 0,
                        'total_items' => $ksvBidang['totalItems'] ?? count($ksvItems),
                        'group_notes_json' => json_encode($ksvBidang['groupNotes'] ?? [], JSON_UNESCAPED_UNICODE),
                        'sumber' => $meta['sumber'] ?? '14. KONSERVASI',
                        'tanggal_data' => $meta['tanggalData'] ?? '2026-12-10',
                        'sort_order' => $ksvOrder,
                    ]
                );

                DB::table('standar_item')->where('bidang_id', $targetBidangId)->delete();

                $baseOrder = (int) (DB::table('standar_item')->max('sort_order') ?? 0);
                foreach (array_chunk($ksvItems, 150) as $chunk) {
                    $rows = [];
                    foreach ($chunk as $it) {
                        $baseOrder++;
                        $storedReal = !empty($it['realDetail']) && is_array($it['realDetail'])
                            ? $it['realDetail']
                            : ($it['real'] ?? []);
                        $rows[] = [
                            'id' => $it['id'],
                            'bidang_id' => $targetBidangId,
                            'sec' => $it['sec'],
                            'sub_sec' => $it['subSec'] ?? null,
                            'grp_code' => $it['grpCode'] ?? null,
                            'grp_name' => mb_substr($it['grpName'] ?? '', 0, 250),
                            'sub_grp' => !empty($it['subGrp']) ? mb_substr($it['subGrp'], 0, 250) : null,
                            'item_no' => $it['no'] ?? null,
                            'nama' => $it['nama'],
                            'std_vol' => $it['stdVol'] ?? 1,
                            'satuan' => $it['satuan'] ?? 'Unit',
                            'realisasi_json' => json_encode($storedReal, JSON_UNESCAPED_UNICODE),
                            'kondisi' => $it['kondisi'] ?? null,
                            'keterangan' => $it['ket'] ?? null,
                            'sort_order' => $baseOrder,
                        ];
                    }
                    DB::table('standar_item')->insert($rows);
                }

                foreach ($ksvRekapList as $rk) {
                    DB::table('standar_rekap')->updateOrInsert(
                        ['id' => $rk['id']],
                        [
                            'bidang_id' => $rk['bidangId'],
                            'satdik_id' => $rk['satdikId'],
                            'prasarana_total' => $rk['prasaranaTotal'] ?? 0,
                            'prasarana_terpenuhi' => $rk['prasaranaTerpenuhi'] ?? 0,
                            'prasarana_sebagian' => $rk['prasaranaSebagian'] ?? 0,
                            'prasarana_kosong' => $rk['prasaranaKosong'] ?? 0,
                            'sarana_total' => $rk['saranaTotal'] ?? 0,
                            'sarana_terpenuhi' => $rk['saranaTerpenuhi'] ?? 0,
                            'sarana_sebagian' => $rk['saranaSebagian'] ?? 0,
                            'sarana_kosong' => $rk['saranaKosong'] ?? 0,
                            'total_items' => $rk['totalItems'] ?? 0,
                            'total_terpenuhi' => $rk['totalTerpenuhi'] ?? 0,
                            'total_sebagian' => $rk['totalSebagian'] ?? 0,
                            'total_kosong' => $rk['totalKosong'] ?? 0,
                            'persen_prasarana' => $rk['persenPrasarana'] ?? 0,
                            'persen_sarana' => $rk['persenSarana'] ?? 0,
                            'persen_total' => $rk['persenTotal'] ?? 0,
                            'std_vol_sum' => $rk['stdVolSum'] ?? 0,
                            'real_vol_sum' => $rk['realVolSum'] ?? 0,
                        ]
                    );
                }

                // Migrasi catatan spesifik kampus lama (mis. Sarpras Prodi MP AUP / Pasca AUP) dari kolom global ke realisasi_json[satdikId].ket
                $legacyNoteRows = DB::table('standar_item')
                    ->whereNotNull('keterangan')
                    ->where('keterangan', '!=', '')
                    ->where('bidang_id', '!=', $targetBidangId)
                    ->get();

                foreach ($legacyNoteRows as $lRow) {
                    $rawReal = !empty($lRow->realisasi_json) ? (json_decode($lRow->realisasi_json, true) ?: []) : [];
                    $noteText = trim((string) $lRow->keterangan);
                    if ($noteText === '' || empty($rawReal)) {
                        continue;
                    }
                    $assignSid = null;
                    if (count($rawReal) === 1) {
                        $assignSid = (string) array_key_first($rawReal);
                    } elseif (preg_match('/\b(MP AUP|Poltek AUP)\b/i', $noteText) && array_key_exists('poltek-aup', $rawReal)) {
                        $assignSid = 'poltek-aup';
                    }
                    if ($assignSid !== null) {
                        $normMap = [];
                        foreach ($rawReal as $rkSid => $rkEntry) {
                            $normMap[(string) $rkSid] = $this->normalizeCampusBreakdown($rkEntry, $lRow->kondisi);
                        }
                        if (empty($normMap[$assignSid]['ket'])) {
                            $normMap[$assignSid]['ket'] = $noteText;
                        }
                        DB::table('standar_item')
                            ->where('id', $lRow->id)
                            ->update([
                                'realisasi_json' => json_encode($normMap, JSON_UNESCAPED_UNICODE),
                                'keterangan' => null,
                            ]);
                    }
                }

                DB::table('system_settings')->updateOrInsert(
                    ['setting_key' => self::DATASET_SYNC_KEY],
                    [
                        'setting_value' => json_encode([
                            'syncedAt' => now()->format('Y-m-d H:i:s'),
                            'bidangId' => $targetBidangId,
                            'satdikId' => 'akkp-wakatobi',
                            'itemsCount' => count($ksvItems),
                        ], JSON_UNESCAPED_UNICODE),
                        'updated_by' => 'system_auto_sync',
                        'updated_at' => now(),
                    ]
                );
            });
        } catch (\Throwable $e) {
            // Jangan gagalkan request GET bila koneksi/readonly bermasalah
        }
    }
}
