<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AsramaGedung;
use App\Models\GedungBangunan;
use App\Models\KapalLatih;
use App\Models\StandarBidang;
use App\Models\StandarItem;
use App\Models\TambakRekap;
use App\Models\TambakUnit;
use App\Models\TanahBidang;
use App\Services\AsramaService;
use App\Services\SatdikMapService;
use App\Services\StandarSarprasService;
use App\Services\TambakService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BulkImportController extends Controller
{
    public function __construct(
        private AsramaService $asramaService,
        private StandarSarprasService $standarService,
        private TambakService $tambakService,
        private SatdikMapService $satdikMap
    ) {
    }

    private function normKey(?string $raw): string
    {
        $s = mb_strtolower(trim((string) ($raw ?? '')), 'UTF-8');
        return (string) preg_replace('/[^a-z0-9]+/u', '', $s);
    }

    /**
     * Normalisasi konteks Sub-Ruang & Sub-Kategori Standar Sarpras agar
     * "a. Ruang Praktik — B. Peralatan" cocok dengan "Ruang Praktik — Peralatan",
     * dan "A. Perabot" cocok dengan "Perabot".
     */
    private function normSubGrp(?string $raw): string
    {
        $s = trim((string) ($raw ?? ''));
        if ($s === '' || $s === '-') {
            return '';
        }
        $parts = preg_split('/\s*(?:—|--|•|\|)\s*/u', $s) ?: [$s];
        $cleaned = [];
        foreach ($parts as $idx => $p) {
            $seg = trim($p);
            if ($seg === '') {
                continue;
            }
            if ($idx === 0) {
                $seg = (string) preg_replace('/^[a-z]\.\s*/iu', '', $seg);
            }
            $seg = (string) preg_replace('/^[abc]\.\s*/iu', '', $seg);
            if (mb_strtolower($seg, 'UTF-8') === 'peralatan utama') {
                $seg = 'peralatan';
            }
            $nk = $this->normKey($seg);
            if ($nk !== '') {
                $cleaned[] = $nk;
            }
        }
        return implode('::', $cleaned);
    }

    public function status(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'endpoint' => 'bulk_import',
            'ready' => true,
            'mode' => 'smart_upsert',
            'message' => 'Endpoint Batch Import Excel (Smart Upsert Anti-Doubel) siap menerima metode POST JSON.',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $payload = $request->all();
        if (!is_array($payload)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Format JSON tidak valid.',
            ], 400);
        }

        $inBuildings = isset($payload['buildings']) && is_array($payload['buildings']) ? $payload['buildings'] : [];
        $inTambak = isset($payload['tambakUnits']) && is_array($payload['tambakUnits']) ? $payload['tambakUnits'] : [];
        $inStandar = isset($payload['standarItems']) && is_array($payload['standarItems']) ? $payload['standarItems'] : [];
        $inTanah = isset($payload['tanahParcels']) && is_array($payload['tanahParcels']) ? $payload['tanahParcels'] : [];
        $inKapal = isset($payload['kapalVessels']) && is_array($payload['kapalVessels']) ? $payload['kapalVessels'] : [];
        $inGedung = isset($payload['gedungItems']) && is_array($payload['gedungItems']) ? $payload['gedungItems'] : [];

        if (
            empty($inBuildings)
            && empty($inTambak)
            && empty($inStandar)
            && empty($inTanah)
            && empty($inKapal)
            && empty($inGedung)
        ) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada baris data valid untuk diimpor.',
            ], 400);
        }

        $this->standarService->ensureLatestDatasetSync();
        $satdikNameMap = $this->satdikMap->getNameMap();

        try {
            $result = DB::transaction(function () use (
                $inBuildings,
                $inTambak,
                $inStandar,
                $inTanah,
                $inKapal,
                $inGedung,
                $satdikNameMap
            ) {
                $upsertedBuildingsMap = [];
                $upsertedTambakMap = [];
                $upsertedStandarMap = [];
                $upsertedTanahMap = [];
                $upsertedKapalMap = [];
                $upsertedGedungMap = [];

                $affectedAsramaSatdik = [];
                $affectedTambakSatdik = [];
                $affectedStandarBidang = [];

                $stats = [
                    'created' => 0,
                    'updated' => 0,
                    'modules' => [
                        'buildings' => ['created' => 0, 'updated' => 0],
                        'tambakUnits' => ['created' => 0, 'updated' => 0],
                        'standarItems' => ['created' => 0, 'updated' => 0],
                        'tanahParcels' => ['created' => 0, 'updated' => 0],
                        'kapalVessels' => ['created' => 0, 'updated' => 0],
                        'gedungItems' => ['created' => 0, 'updated' => 0],
                    ],
                ];

                // =============================================================
                // 1. GEDUNG ASRAMA (Smart Upsert: ID atau Satdik + Kampus + Nama)
                // =============================================================
                $asramaCacheBySatdik = [];
                foreach ($inBuildings as $b) {
                    if (empty($b['nama']) || empty($b['satdikId'])) {
                        continue;
                    }
                    $satdikId = trim((string) $b['satdikId']);
                    $nama = trim((string) $b['nama']);
                    $kampus = !empty($b['kampus']) ? trim((string) $b['kampus']) : 'Kampus Utama';
                    $luasM2 = isset($b['luasM2']) ? max(0.0, (float) $b['luasM2']) : 0.0;
                    $kapasitas = isset($b['kapasitas']) && (float) $b['kapasitas'] > 0
                        ? (float) $b['kapasitas']
                        : ($luasM2 > 0 ? floor($luasM2 / 4) : 0.0);

                    $rawStatus = !empty($b['status']) ? trim((string) $b['status']) : 'Digunakan';
                    $statusLower = strtolower($rawStatus);
                    if (str_contains($statusLower, 'tidak') || str_contains($statusLower, 'berat') || str_contains($statusLower, 'kosong')) {
                        $status = 'Tidak Digunakan';
                    } elseif (str_contains($statusLower, 'renov') || str_contains($statusLower, 'ringan') || str_contains($statusLower, 'perlu')) {
                        $status = 'Perlu Renovasi';
                    } else {
                        $status = 'Digunakan';
                    }

                    if (!isset($asramaCacheBySatdik[$satdikId])) {
                        $asramaCacheBySatdik[$satdikId] = AsramaGedung::where('satdik_id', $satdikId)->get()->all();
                    }

                    $candidateId = !empty($b['id']) ? trim((string) $b['id']) : '';
                    $normNama = $this->normKey($nama);
                    $normKampus = $this->normKey($kampus);

                    $matched = null;
                    if ($candidateId !== '') {
                        $matched = AsramaGedung::find($candidateId);
                    }
                    if (!$matched) {
                        foreach ($asramaCacheBySatdik[$satdikId] as $row) {
                            if ($this->normKey($row->nama) !== $normNama) {
                                continue;
                            }
                            $rowKampus = $this->normKey($row->kampus);
                            if (
                                $rowKampus === $normKampus
                                || $normKampus === ''
                                || $normKampus === 'kampusutama'
                                || $rowKampus === ''
                                || $rowKampus === 'kampusutama'
                            ) {
                                $matched = $row;
                                break;
                            }
                        }
                    }

                    $values = [
                        'satdik_id' => $satdikId,
                        'kampus' => $kampus,
                        'nama' => $nama,
                        'peruntukan' => !empty($b['peruntukan']) ? trim((string) $b['peruntukan']) : ($matched?->peruntukan ?: 'Taruna Putra'),
                        'jumlah_kamar' => isset($b['jumlahKamar']) ? max(0, (int) $b['jumlahKamar']) : (int) ($matched?->jumlah_kamar ?? 0),
                        'luas_m2' => $luasM2,
                        'kapasitas' => $kapasitas,
                        'status' => $status,
                        'keterangan' => isset($b['keterangan']) && trim((string) $b['keterangan']) !== ''
                            ? trim((string) $b['keterangan'])
                            : ($matched?->keterangan ?? ''),
                    ];
                    if (!empty($b['rincian']) && is_array($b['rincian'])) {
                        $values['rincian_json'] = json_encode($b['rincian'], JSON_UNESCAPED_UNICODE);
                    }

                    if ($matched) {
                        $matched->update($values);
                        $saved = $matched->fresh();
                        $stats['updated']++;
                        $stats['modules']['buildings']['updated']++;
                    } else {
                        $cleanCode = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', str_replace(['poltek-', 'supm-', 'akkp-', 'kp-'], '', $satdikId)));
                        $cleanCode = substr($cleanCode, 0, 4) ?: 'ASR';
                        if ($candidateId === '' || AsramaGedung::where('id', $candidateId)->exists()) {
                            do {
                                $candidateId = 'ASR-' . $cleanCode . '-' . random_int(100, 9999);
                            } while (AsramaGedung::where('id', $candidateId)->exists());
                        }
                        $values['id'] = $candidateId;
                        $values['rincian_json'] = $values['rincian_json'] ?? null;
                        $saved = AsramaGedung::create($values)->fresh();
                        $asramaCacheBySatdik[$satdikId][] = $saved;
                        $stats['created']++;
                        $stats['modules']['buildings']['created']++;
                    }

                    $upsertedBuildingsMap[$saved->id] = $this->asramaService->formatBuilding($saved);
                    $affectedAsramaSatdik[$satdikId] = true;
                }

                $updatedAsramaSummary = [];
                foreach (array_keys($affectedAsramaSatdik) as $sid) {
                    $sumRow = $this->asramaService->recalculateRekap($sid, 'Import Excel SIM-SARPRAS');
                    if ($sumRow) {
                        $updatedAsramaSummary[] = $sumRow;
                    }
                }

                // =============================================================
                // 2. TAMBAK & KOLAM (Smart Upsert: ID atau Satdik + Nama Unit)
                // =============================================================
                $tambakCacheBySatdik = [];
                foreach ($inTambak as $tb) {
                    if (empty($tb['nama']) || empty($tb['satdikId'])) {
                        continue;
                    }
                    $satdikId = trim((string) $tb['satdikId']);
                    $nama = trim((string) $tb['nama']);
                    $jenis = !empty($tb['jenis']) ? trim((string) $tb['jenis']) : 'Tambak';
                    $luasM2 = isset($tb['luasM2']) ? max(0.0, (float) $tb['luasM2']) : 0.0;
                    $kampusLokasi = !empty($tb['kampusLokasi']) ? trim((string) $tb['kampusLokasi']) : '-';
                    $pelataran = !empty($tb['pelataran']) ? trim((string) $tb['pelataran']) : 'HDPE';

                    if (!isset($tambakCacheBySatdik[$satdikId])) {
                        $tambakCacheBySatdik[$satdikId] = TambakUnit::where('satdik_id', $satdikId)->get()->all();
                    }

                    $candidateId = !empty($tb['id']) ? trim((string) $tb['id']) : '';
                    $normNama = $this->normKey($nama);

                    $matched = null;
                    if ($candidateId !== '') {
                        $matched = TambakUnit::find($candidateId);
                    }
                    if (!$matched) {
                        foreach ($tambakCacheBySatdik[$satdikId] as $row) {
                            if ($this->normKey($row->nama) === $normNama) {
                                $matched = $row;
                                break;
                            }
                        }
                    }

                    $values = [
                        'satdik_id' => $satdikId,
                        'nama' => $nama,
                        'jenis' => $jenis,
                        'kampus_lokasi' => $kampusLokasi !== '-' ? $kampusLokasi : ($matched?->kampus_lokasi ?: '-'),
                        'luas_m2' => $luasM2,
                        'luas_label' => !empty($tb['luasLabel'])
                            ? trim((string) $tb['luasLabel'])
                            : ($luasM2 > 0 ? number_format($luasM2, 0, ',', '.') . ' m2' : ($matched?->luas_label ?: '-')),
                        'kondisi' => !empty($tb['kondisi']) ? trim((string) $tb['kondisi']) : ($matched?->kondisi ?: 'Baik'),
                        'fungsi' => !empty($tb['fungsi']) ? trim((string) $tb['fungsi']) : ($matched?->fungsi ?: 'Budidaya Perikanan'),
                        'status_operasional' => !empty($tb['statusOperasional']) ? trim((string) $tb['statusOperasional']) : ($matched?->status_operasional ?: 'Aktif Budidaya'),
                        'pelataran' => $pelataran,
                        'pelataran_kategori' => !empty($tb['pelataranKategori'])
                            ? trim((string) $tb['pelataranKategori'])
                            : $this->tambakService->resolvePelataranKategori($pelataran),
                        'listrik' => !empty($tb['listrik']) ? trim((string) $tb['listrik']) : ($matched?->listrik ?: '-'),
                        'kincir' => !empty($tb['kincir']) ? trim((string) $tb['kincir']) : ($matched?->kincir ?: '-'),
                        'jumlah_kincir' => isset($tb['jumlahKincir']) ? max(0, (int) $tb['jumlahKincir']) : (int) ($matched?->jumlah_kincir ?? 0),
                        'lokasi_label' => !empty($tb['lokasiLabel']) ? trim((string) $tb['lokasiLabel']) : ($kampusLokasi !== '-' ? $kampusLokasi : ($matched?->lokasi_label ?: '-')),
                        'keterangan' => isset($tb['keterangan']) && trim((string) $tb['keterangan']) !== ''
                            ? trim((string) $tb['keterangan'])
                            : ($matched?->keterangan ?? ''),
                    ];

                    if ($matched) {
                        $matched->update($values);
                        $saved = $matched->fresh();
                        $stats['updated']++;
                        $stats['modules']['tambakUnits']['updated']++;
                    } else {
                        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $satdikId), -3)) ?: 'TBK';
                        if ($candidateId === '' || TambakUnit::where('id', $candidateId)->exists()) {
                            do {
                                $candidateId = 'TBK-' . $prefix . '-' . random_int(100, 9999);
                            } while (TambakUnit::where('id', $candidateId)->exists());
                        }
                        $nextNo = (int) (TambakUnit::where('satdik_id', $satdikId)->max('no_urut') ?? 0) + 1;
                        $values['id'] = $candidateId;
                        $values['no_urut'] = isset($tb['noUrut']) ? (int) $tb['noUrut'] : $nextNo;
                        $values['map_url'] = isset($tb['mapUrl']) ? trim((string) $tb['mapUrl']) : '';
                        $saved = TambakUnit::create($values)->fresh();
                        $tambakCacheBySatdik[$satdikId][] = $saved;
                        $stats['created']++;
                        $stats['modules']['tambakUnits']['created']++;
                    }

                    $upsertedTambakMap[$saved->id] = $saved;
                    $affectedTambakSatdik[$satdikId] = true;
                }

                $updatedTambakSummary = [];
                $tambakSatMap = [];
                foreach (array_keys($affectedTambakSatdik) as $sid) {
                    $sumRow = $this->tambakService->recalculateRekap($sid);
                    if ($sumRow) {
                        $updatedTambakSummary[] = $sumRow;
                        $tambakSatMap[$sid] = [
                            'nama' => $sumRow['namaSatdik'] ?? ($satdikNameMap[$sid] ?? $sid),
                            'jenjang' => $sumRow['jenjang'] ?? 'Politeknik',
                        ];
                    }
                }
                $formattedTambakUnits = [];
                foreach ($upsertedTambakMap as $tRow) {
                    $formattedTambakUnits[] = $this->tambakService->formatUnit($tRow, $tambakSatMap);
                }

                // =============================================================
                // 3. STANDAR MINIMAL SARPRAS PRODI (Smart Upsert Hierarki + Merge B/RR/RB/JML)
                // =============================================================
                $bidangCache = [];
                $standarItemsCache = [];
                $bidangExtraSatdiks = [];

                foreach ($inStandar as $st) {
                    if (empty($st['nama']) || empty($st['bidangId'])) {
                        continue;
                    }
                    $bidangId = trim((string) $st['bidangId']);
                    if (!array_key_exists($bidangId, $bidangCache)) {
                        $bidangCache[$bidangId] = StandarBidang::find($bidangId);
                    }
                    $bidRow = $bidangCache[$bidangId];
                    if (!$bidRow) {
                        continue;
                    }

                    if (!isset($standarItemsCache[$bidangId])) {
                        $standarItemsCache[$bidangId] = StandarItem::where('bidang_id', $bidangId)
                            ->orderBy('sort_order')
                            ->orderBy('id')
                            ->get()
                            ->all();
                    }

                    $secRaw = strtoupper(trim((string) ($st['sec'] ?? 'B')));
                    $sec = (str_starts_with($secRaw, 'A') || str_contains($secRaw, 'PRASARANA')) ? 'A' : 'B';
                    $grpCode = !empty($st['grpCode']) ? trim((string) $st['grpCode']) : ($sec . '.1');
                    $subSec = !empty($st['subSec'])
                        ? trim((string) $st['subSec'])
                        : ($sec === 'B' && str_starts_with(strtoupper($grpCode), 'B.1') ? 'B.1' : ($sec === 'B' ? 'B.2' : 'A'));
                    $grpName = !empty($st['grpName']) ? trim((string) $st['grpName']) : '';
                    $subGrp = isset($st['subGrp']) && trim((string) $st['subGrp']) !== '-' ? trim((string) $st['subGrp']) : '';
                    $itemNo = !empty($st['no']) ? trim((string) $st['no']) : '';
                    $nama = trim((string) $st['nama']);
                    $stdVol = isset($st['stdVol']) && (float) $st['stdVol'] > 0 ? (float) $st['stdVol'] : 1.0;
                    $satuan = !empty($st['satuan']) ? trim((string) $st['satuan']) : 'Unit';

                    $candidateId = !empty($st['id']) ? trim((string) $st['id']) : '';
                    $normNama = $this->normKey($nama);
                    $normGrpCode = $this->normKey($grpCode);
                    $normSub = $this->normSubGrp($subGrp);
                    $normNo = $this->normKey($itemNo);

                    $matched = null;

                    // Tier 1: Explicit ID
                    if ($candidateId !== '') {
                        foreach ($standarItemsCache[$bidangId] as $row) {
                            if ($row->id === $candidateId) {
                                $matched = $row;
                                break;
                            }
                        }
                    }

                    // Tier 2: Exact hierarchy (sec + grp_code + sub_grp + nama)
                    if (!$matched) {
                        $candidates = [];
                        foreach ($standarItemsCache[$bidangId] as $row) {
                            if (
                                $row->sec === $sec
                                && $this->normKey($row->grp_code) === $normGrpCode
                                && $this->normSubGrp($row->sub_grp) === $normSub
                                && $this->normKey($row->nama) === $normNama
                            ) {
                                $candidates[] = $row;
                            }
                        }
                        if (count($candidates) === 1) {
                            $matched = $candidates[0];
                        } elseif (count($candidates) > 1) {
                            foreach ($candidates as $cand) {
                                if ($normNo !== '' && $this->normKey($cand->item_no) === $normNo) {
                                    $matched = $cand;
                                    break;
                                }
                            }
                            if (!$matched) {
                                foreach ($candidates as $cand) {
                                    if (abs((float) $cand->std_vol - $stdVol) < 0.01 && $this->normKey($cand->satuan) === $this->normKey($satuan)) {
                                        $matched = $cand;
                                        break;
                                    }
                                }
                            }
                            if (!$matched) {
                                $matched = $candidates[0];
                            }
                        }
                    }

                    // Tier 3: Fallback bila user tidak mengisi sub_grp pada template datar
                    if (!$matched && $normSub === '') {
                        $grpCandidates = [];
                        foreach ($standarItemsCache[$bidangId] as $row) {
                            if (
                                $row->sec === $sec
                                && $this->normKey($row->grp_code) === $normGrpCode
                                && $this->normKey($row->nama) === $normNama
                            ) {
                                $grpCandidates[] = $row;
                            }
                        }
                        if (count($grpCandidates) === 1) {
                            $matched = $grpCandidates[0];
                        } elseif (count($grpCandidates) > 1 && $normNo !== '') {
                            foreach ($grpCandidates as $cand) {
                                if ($this->normKey($cand->item_no) === $normNo) {
                                    $matched = $cand;
                                    break;
                                }
                            }
                        }
                    }

                    // Tier 4: Fallback bila kode kelompok generik/default & nama item unik di bidang+seksi tersebut
                    if (!$matched && ($grpCode === ($sec . '.1') || $grpCode === '-')) {
                        $secCandidates = [];
                        foreach ($standarItemsCache[$bidangId] as $row) {
                            if ($row->sec === $sec && $this->normKey($row->nama) === $normNama) {
                                $secCandidates[] = $row;
                            }
                        }
                        if (count($secCandidates) === 1) {
                            $matched = $secCandidates[0];
                        }
                    }

                    $rawKondisi = !empty($st['kondisi']) ? trim((string) $st['kondisi']) : null;
                    $existingReal = ($matched && !empty($matched->realisasi_json))
                        ? (json_decode($matched->realisasi_json, true) ?: [])
                        : [];

                    // Petakan kolom Catatan pada baris Excel ke Politeknik/Satdik target (tidak menimpa kampus lain)
                    $inRowKet = !empty($st['ket'] ?? ($st['keterangan'] ?? null))
                        ? trim((string) ($st['ket'] ?? $st['keterangan']))
                        : '';
                    $targetImportSids = [];
                    if (!empty($st['realDetail']) && is_array($st['realDetail'])) {
                        $targetImportSids = array_keys($st['realDetail']);
                    } elseif (!empty($st['real']) && is_array($st['real'])) {
                        $targetImportSids = array_keys($st['real']);
                    } elseif (!empty($st['realSatdikId'] ?? ($st['satdikId'] ?? ''))) {
                        $targetImportSids = [trim((string) ($st['realSatdikId'] ?? $st['satdikId']))];
                    }

                    $stForMerge = $st;
                    $globalKetForNew = null;
                    if ($inRowKet !== '') {
                        if (count($targetImportSids) === 1) {
                            $onlySid = (string) $targetImportSids[0];
                            $stForMerge['ketMap'] = array_merge(
                                is_array($st['ketMap'] ?? null) ? $st['ketMap'] : [],
                                [$onlySid => $inRowKet]
                            );
                        } elseif (empty($targetImportSids)) {
                            $globalKetForNew = $inRowKet;
                        }
                    }

                    $mergedReal = $this->standarService->mergeRealisasiFromInput(
                        $stForMerge,
                        $existingReal,
                        $rawKondisi ?? $matched?->kondisi,
                        $ignoredChanged,
                        true
                    );
                    $finalKondisi = $this->standarService->deriveDominantKondisi($mergedReal, $rawKondisi ?? $matched?->kondisi);

                    foreach (array_keys($mergedReal) as $rkSid) {
                        if ($rkSid !== '') {
                            $bidangExtraSatdiks[$bidangId][$rkSid] = true;
                        }
                    }

                    if ($matched) {
                        $upd = [
                            'std_vol' => $stdVol,
                            'satuan' => $satuan,
                            'realisasi_json' => json_encode($mergedReal, JSON_UNESCAPED_UNICODE),
                            'kondisi' => $finalKondisi,
                        ];
                        if ($grpName !== '' && !in_array($grpName, ['FASILITAS STANDAR', 'Prasarana Standar', 'Sarana Praktikum', '-'], true)) {
                            $upd['grp_name'] = mb_substr($grpName, 0, 250);
                        }
                        if ($subGrp !== '') {
                            $upd['sub_grp'] = mb_substr($subGrp, 0, 250);
                        }
                        if ($itemNo !== '') {
                            $upd['item_no'] = $itemNo;
                        }
                        if ($globalKetForNew !== null) {
                            $upd['keterangan'] = $globalKetForNew;
                        }
                        $matched->update($upd);
                        $saved = $matched->fresh();
                        $stats['updated']++;
                        $stats['modules']['standarItems']['updated']++;
                    } else {
                        $codePrefix = !empty($bidRow->code) ? $bidRow->code : 'STD';
                        if ($candidateId === '' || StandarItem::where('id', $candidateId)->exists()) {
                            do {
                                $candidateId = $codePrefix . '-' . $sec . '-' . random_int(100, 9999);
                            } while (StandarItem::where('id', $candidateId)->exists());
                        }
                        $nextOrder = (int) (StandarItem::where('bidang_id', $bidangId)->max('sort_order') ?? 0) + 1;
                        $saved = StandarItem::create([
                            'id' => $candidateId,
                            'bidang_id' => $bidangId,
                            'sec' => $sec,
                            'sub_sec' => $subSec,
                            'grp_code' => $grpCode,
                            'grp_name' => mb_substr($grpName !== '' ? $grpName : 'FASILITAS STANDAR', 0, 250),
                            'sub_grp' => $subGrp !== '' ? mb_substr($subGrp, 0, 250) : null,
                            'item_no' => $itemNo !== '' ? $itemNo : null,
                            'nama' => $nama,
                            'std_vol' => $stdVol,
                            'satuan' => $satuan,
                            'realisasi_json' => json_encode($mergedReal, JSON_UNESCAPED_UNICODE),
                            'kondisi' => $finalKondisi,
                            'keterangan' => $globalKetForNew,
                            'sort_order' => $nextOrder,
                        ])->fresh();
                        $standarItemsCache[$bidangId][] = $saved;
                        $stats['created']++;
                        $stats['modules']['standarItems']['created']++;
                    }

                    $upsertedStandarMap[$saved->id] = $this->standarService->formatItem($saved);
                    $affectedStandarBidang[$bidangId] = true;
                }

                $updatedStandarBidang = [];
                $updatedStandarRekap = [];
                foreach (array_keys($affectedStandarBidang) as $bid) {
                    $bRow = StandarBidang::find($bid);
                    if ($bRow && !empty($bidangExtraSatdiks[$bid])) {
                        $curSids = !empty($bRow->satdik_ids_json) ? (json_decode($bRow->satdik_ids_json, true) ?: []) : [];
                        $sidAdded = false;
                        foreach (array_keys($bidangExtraSatdiks[$bid]) as $extraSid) {
                            if (!in_array($extraSid, $curSids, true)) {
                                $curSids[] = $extraSid;
                                $sidAdded = true;
                            }
                        }
                        if ($sidAdded) {
                            $bRow->update(['satdik_ids_json' => json_encode($curSids, JSON_UNESCAPED_UNICODE)]);
                        }
                    }

                    $calc = $this->standarService->recalculateRekap($bid);
                    if (!empty($calc['bidang'])) {
                        $updatedStandarBidang[] = $calc['bidang'];
                    }
                    foreach (($calc['rekap'] ?? []) as $rkRow) {
                        $updatedStandarRekap[] = $rkRow;
                    }
                }

                // =============================================================
                // 4. BIDANG TANAH (Smart Upsert: ID / Satdik+NoSertifikat / Satdik+Nama+Alamat)
                // =============================================================
                $tanahCacheBySatdik = [];
                foreach ($inTanah as $idx => $t) {
                    $sid = trim((string) ($t['satdikId'] ?? ''));
                    if ($sid === '') {
                        continue;
                    }
                    $noSertifikat = isset($t['noSertifikat']) && trim((string) $t['noSertifikat']) !== ''
                        ? trim((string) $t['noSertifikat'])
                        : '-';
                    $nama = trim((string) ($t['namaBidang'] ?? ($t['nama'] ?? '')));
                    if ($nama === '') {
                        $sName = $satdikNameMap[$sid] ?? $sid;
                        $nama = 'Lahan ' . $sName . ($noSertifikat !== '-' ? " ({$noSertifikat})" : '');
                    }
                    $luasM2 = isset($t['luasM2']) ? max(0, (float) $t['luasM2']) : 0;
                    $luasHa = isset($t['luasHa']) && (float) $t['luasHa'] > 0 ? (float) $t['luasHa'] : round($luasM2 / 10000, 4);
                    $alamat = isset($t['alamat']) ? trim((string) $t['alamat']) : (isset($t['lokasi']) ? trim((string) $t['lokasi']) : '');

                    if (!isset($tanahCacheBySatdik[$sid])) {
                        $tanahCacheBySatdik[$sid] = TanahBidang::where('satdik_id', $sid)->get()->all();
                    }

                    $candidateId = !empty($t['id']) ? trim((string) $t['id']) : '';
                    $normCert = ($noSertifikat !== '-' && $noSertifikat !== '') ? $this->normKey($noSertifikat) : '';
                    $normNama = $this->normKey($nama);
                    $normAlamat = $this->normKey($alamat);

                    $matched = null;
                    if ($candidateId !== '') {
                        $matched = TanahBidang::find($candidateId);
                    }
                    if (!$matched) {
                        foreach ($tanahCacheBySatdik[$sid] as $row) {
                            $rowCert = ($row->no_sertifikat && $row->no_sertifikat !== '-') ? $this->normKey($row->no_sertifikat) : '';
                            if ($normCert !== '' && $rowCert !== '' && $rowCert === $normCert) {
                                $matched = $row;
                                break;
                            }
                            if ($normCert === '' && $rowCert === '' && $this->normKey($row->nama_bidang) === $normNama) {
                                if ($normAlamat !== '' && $this->normKey($row->alamat) === $normAlamat) {
                                    $matched = $row;
                                    break;
                                }
                                if ($normAlamat === '' && abs((float) $row->luas_m2 - $luasM2) < 0.01) {
                                    $matched = $row;
                                    break;
                                }
                            }
                        }
                    }

                    $fotoVal = isset($t['fotoSatelit']) && trim((string) $t['fotoSatelit']) !== ''
                        ? trim((string) $t['fotoSatelit'])
                        : (isset($t['foto']) && trim((string) $t['foto']) !== '' ? trim((string) $t['foto']) : ($matched?->foto_satelit ?? ''));

                    $values = [
                        'satdik_id' => $sid,
                        'nama_bidang' => $nama,
                        'kode_bmn' => !empty($t['kodeBmn']) ? trim((string) $t['kodeBmn']) : ($matched?->kode_bmn ?: '2.01.01.01.001.0001'),
                        'nup' => isset($t['nup']) ? max(1, (int) $t['nup']) : (int) ($matched?->nup ?: ($idx + 1)),
                        'luas_m2' => $luasM2,
                        'luas_ha' => $luasHa,
                        'status_sertifikat' => !empty($t['statusSertifikat'])
                            ? trim((string) $t['statusSertifikat'])
                            : ($matched?->status_sertifikat ?: ($noSertifikat !== '-' ? 'Sertifikat Hak Pakai (SHP)' : 'Dalam Proses BPN')),
                        'no_sertifikat' => $noSertifikat,
                        'tanggal_sertifikat' => !empty($t['tanggalSertifikat']) && $t['tanggalSertifikat'] !== '-'
                            ? trim((string) $t['tanggalSertifikat'])
                            : ($matched?->tanggal_sertifikat ?: '-'),
                        'atas_nama' => !empty($t['atasNama'])
                            ? trim((string) $t['atasNama'])
                            : ($matched?->atas_nama ?: 'Pemerintah RI c.q. Kementerian Kelautan dan Perikanan'),
                        'peruntukan' => !empty($t['peruntukan'])
                            ? trim((string) $t['peruntukan'])
                            : ($matched?->peruntukan ?: 'Kampus & Fasilitas Akademik'),
                        'status_pemanfaatan' => !empty($t['statusPemanfaatan'])
                            ? trim((string) $t['statusPemanfaatan'])
                            : ($matched?->status_pemanfaatan ?: 'Digunakan Sendiri (Operasional)'),
                        'alamat' => $alamat !== '' ? $alamat : ($matched?->alamat ?? ''),
                        'kota' => !empty($t['kota']) ? trim((string) $t['kota']) : ($matched?->kota ?? ''),
                        'provinsi' => !empty($t['provinsi']) ? trim((string) $t['provinsi']) : ($matched?->provinsi ?? ''),
                        'tahun_perolehan' => isset($t['tahunPerolehan']) && (int) $t['tahunPerolehan'] > 0
                            ? (int) $t['tahunPerolehan']
                            : (int) ($matched?->tahun_perolehan ?: (int) date('Y')),
                        'asal_perolehan' => !empty($t['asalPerolehan']) ? trim((string) $t['asalPerolehan']) : ($matched?->asal_perolehan ?: 'APBN'),
                        'keterangan' => isset($t['keterangan']) && trim((string) $t['keterangan']) !== ''
                            ? trim((string) $t['keterangan'])
                            : ($matched?->keterangan ?? ''),
                        'foto_satelit' => $fotoVal,
                    ];

                    if ($matched) {
                        $matched->update($values);
                        $saved = $matched->fresh();
                        $stats['updated']++;
                        $stats['modules']['tanahParcels']['updated']++;
                    } else {
                        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $sid), -3)) ?: 'TNH';
                        $tId = $candidateId !== '' && !TanahBidang::where('id', $candidateId)->exists()
                            ? $candidateId
                            : ('TNH-' . $prefix . '-' . time() . '-' . ($idx + 1) . '-' . random_int(100, 999));
                        $values['id'] = $tId;
                        $saved = TanahBidang::create($values)->fresh();
                        $tanahCacheBySatdik[$sid][] = $saved;
                        $stats['created']++;
                        $stats['modules']['tanahParcels']['created']++;
                    }

                    $sName = $satdikNameMap[$sid] ?? $sid;
                    $upsertedTanahMap[$saved->id] = [
                        'id' => $saved->id,
                        'satdikId' => $sid,
                        'satdikName' => $sName,
                        'satdikShortName' => $sName,
                        'namaBidang' => $saved->nama_bidang,
                        'kodeBmn' => $saved->kode_bmn,
                        'nup' => (int) $saved->nup,
                        'luasM2' => (float) $saved->luas_m2,
                        'luasHa' => (float) $saved->luas_ha,
                        'statusSertifikat' => $saved->status_sertifikat,
                        'noSertifikat' => $saved->no_sertifikat,
                        'tanggalSertifikat' => $saved->tanggal_sertifikat,
                        'atasNama' => $saved->atas_nama,
                        'peruntukan' => $saved->peruntukan,
                        'statusPemanfaatan' => $saved->status_pemanfaatan,
                        'alamat' => $saved->alamat ?? '',
                        'kota' => $saved->kota ?? '',
                        'provinsi' => $saved->provinsi ?? '',
                        'tahunPerolehan' => (int) $saved->tahun_perolehan,
                        'asalPerolehan' => $saved->asal_perolehan,
                        'keterangan' => $saved->keterangan ?? '',
                        'fotoSatelit' => $saved->foto_satelit ?? '',
                    ];
                }

                // =============================================================
                // 5. KAPAL LATIH (Smart Upsert: ID / Satdik + Nama Kapal)
                // =============================================================
                $kapalCacheBySatdik = [];
                foreach ($inKapal as $idx => $k) {
                    $sid = trim((string) ($k['satdikId'] ?? ''));
                    $namaKapal = trim((string) ($k['namaKapal'] ?? ''));
                    if ($sid === '' || $namaKapal === '') {
                        continue;
                    }

                    if (!isset($kapalCacheBySatdik[$sid])) {
                        $kapalCacheBySatdik[$sid] = KapalLatih::where('satdik_id', $sid)->get()->all();
                    }

                    $candidateId = !empty($k['id']) ? trim((string) $k['id']) : '';
                    $normNama = $this->normKey($namaKapal);
                    $idTrans = !empty($k['idTransmitter']) ? trim((string) $k['idTransmitter']) : '-';
                    $normTrans = ($idTrans !== '-' && $idTrans !== '') ? $this->normKey($idTrans) : '';

                    $matched = null;
                    if ($candidateId !== '') {
                        $matched = KapalLatih::find($candidateId);
                    }
                    if (!$matched) {
                        foreach ($kapalCacheBySatdik[$sid] as $row) {
                            if ($this->normKey($row->nama_kapal) === $normNama) {
                                $matched = $row;
                                break;
                            }
                            $rowTrans = ($row->id_transmitter && $row->id_transmitter !== '-') ? $this->normKey($row->id_transmitter) : '';
                            if ($normTrans !== '' && $rowTrans !== '' && $rowTrans === $normTrans) {
                                $matched = $row;
                                break;
                            }
                        }
                    }

                    $values = [
                        'satdik_id' => $sid,
                        'nama_kapal' => $namaKapal,
                        'tahun_perolehan' => isset($k['tahunPerolehan']) && (int) $k['tahunPerolehan'] > 0
                            ? (int) $k['tahunPerolehan']
                            : (int) ($matched?->tahun_perolehan ?: 2020),
                        'tonage_gt' => isset($k['tonageGt']) ? max(0, (float) $k['tonageGt']) : (float) ($matched?->tonage_gt ?? 0),
                        'panjang_kapal' => isset($k['panjangKapal']) ? max(0, (float) $k['panjangKapal']) : (float) ($matched?->panjang_kapal ?? 0),
                        'jenis_kapal' => !empty($k['jenisKapal']) ? trim((string) $k['jenisKapal']) : ($matched?->jenis_kapal ?: 'Kapal Latih Perikanan'),
                        'kapasitas_bbm' => isset($k['kapasitasBbm']) ? max(0, (float) $k['kapasitasBbm']) : (float) ($matched?->kapasitas_bbm ?? 0),
                        'jumlah_abk' => isset($k['jumlahAbk']) ? max(0, (int) $k['jumlahAbk']) : (int) ($matched?->jumlah_abk ?? 0),
                        'alat_tangkap' => !empty($k['alatTangkap']) && $k['alatTangkap'] !== '-'
                            ? trim((string) $k['alatTangkap'])
                            : ($matched?->alat_tangkap ?: '-'),
                        'id_transmitter' => $idTrans !== '-' ? $idTrans : ($matched?->id_transmitter ?: '-'),
                        'status_bmn' => !empty($k['statusBmn']) ? trim((string) $k['statusBmn']) : ($matched?->status_bmn ?: 'Terdaftar BMN (Aktif Operasional)'),
                        'keterangan' => isset($k['keterangan']) && trim((string) $k['keterangan']) !== ''
                            ? trim((string) $k['keterangan'])
                            : ($matched?->keterangan ?? ''),
                    ];

                    if ($matched) {
                        $matched->update($values);
                        $saved = $matched->fresh();
                        $stats['updated']++;
                        $stats['modules']['kapalVessels']['updated']++;
                    } else {
                        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $sid), -3)) ?: 'KPL';
                        $kId = $candidateId !== '' && !KapalLatih::where('id', $candidateId)->exists()
                            ? $candidateId
                            : ('KPL-' . $prefix . '-' . time() . '-' . ($idx + 1) . '-' . random_int(100, 999));
                        $values['id'] = $kId;
                        $saved = KapalLatih::create($values)->fresh();
                        $kapalCacheBySatdik[$sid][] = $saved;
                        $stats['created']++;
                        $stats['modules']['kapalVessels']['created']++;
                    }

                    $sName = $satdikNameMap[$sid] ?? $sid;
                    $upsertedKapalMap[$saved->id] = [
                        'id' => $saved->id,
                        'satdikId' => $sid,
                        'satdikName' => $sName,
                        'satdikShortName' => $sName,
                        'namaKapal' => $saved->nama_kapal,
                        'tahunPerolehan' => (int) $saved->tahun_perolehan,
                        'tonageGt' => (float) $saved->tonage_gt,
                        'panjangKapal' => (float) $saved->panjang_kapal,
                        'jenisKapal' => $saved->jenis_kapal,
                        'kapasitasBbm' => (float) $saved->kapasitas_bbm,
                        'jumlahAbk' => (int) $saved->jumlah_abk,
                        'alatTangkap' => $saved->alat_tangkap,
                        'idTransmitter' => $saved->id_transmitter,
                        'statusBmn' => $saved->status_bmn,
                        'keterangan' => $saved->keterangan ?? '',
                    ];
                }

                // =============================================================
                // 6. GEDUNG & BANGUNAN (Smart Upsert: ID / Satdik + Kampus + Nama Gedung)
                // =============================================================
                $gedungCacheBySatdik = [];
                foreach ($inGedung as $idx => $g) {
                    $sid = trim((string) ($g['satdikId'] ?? ''));
                    $namaGedung = trim((string) ($g['namaGedung'] ?? ''));
                    if ($sid === '' || $namaGedung === '') {
                        continue;
                    }

                    if (!isset($gedungCacheBySatdik[$sid])) {
                        $gedungCacheBySatdik[$sid] = GedungBangunan::where('satdik_id', $sid)->get()->all();
                    }

                    $defaultKampus = $sid === 'poltek-aup' ? 'Kampus Jakarta' : 'Kampus Utama';
                    $kampus = !empty($g['kampus']) ? trim((string) $g['kampus']) : $defaultKampus;

                    $candidateId = !empty($g['id']) ? trim((string) $g['id']) : '';
                    $normNama = $this->normKey($namaGedung);
                    $normKampus = $this->normKey($kampus);

                    $matched = null;
                    if ($candidateId !== '') {
                        $matched = GedungBangunan::find($candidateId);
                    }
                    if (!$matched) {
                        foreach ($gedungCacheBySatdik[$sid] as $row) {
                            if ($this->normKey($row->nama_gedung) !== $normNama) {
                                continue;
                            }
                            $rowKampus = $this->normKey($row->kampus);
                            if (
                                $rowKampus === $normKampus
                                || $normKampus === ''
                                || $normKampus === 'kampusutama'
                                || $rowKampus === ''
                                || $rowKampus === 'kampusutama'
                            ) {
                                $matched = $row;
                                break;
                            }
                        }
                    }

                    $values = [
                        'satdik_id' => $sid,
                        'kampus' => $kampus,
                        'jenis_gedung' => !empty($g['jenisGedung']) ? trim((string) $g['jenisGedung']) : ($matched?->jenis_gedung ?: 'Gedung Perkuliahan / Ruang Kelas'),
                        'jumlah' => isset($g['jumlah']) && (int) $g['jumlah'] > 0 ? (int) $g['jumlah'] : (int) ($matched?->jumlah ?: 1),
                        'nama_gedung' => $namaGedung,
                        'jumlah_lantai' => isset($g['jumlahLantai']) ? max(0, (int) $g['jumlahLantai']) : (int) ($matched?->jumlah_lantai ?? 1),
                        'luas_m2' => isset($g['luasM2']) ? max(0, (float) $g['luasM2']) : (float) ($matched?->luas_m2 ?? 0),
                    ];

                    if ($matched) {
                        $matched->update($values);
                        $saved = $matched->fresh();
                        $stats['updated']++;
                        $stats['modules']['gedungItems']['updated']++;
                    } else {
                        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $sid), -3)) ?: 'GDG';
                        $gId = $candidateId !== '' && !GedungBangunan::where('id', $candidateId)->exists()
                            ? $candidateId
                            : ('GDG-' . $prefix . '-' . time() . '-' . ($idx + 1) . '-' . random_int(100, 999));
                        $values['id'] = $gId;
                        $saved = GedungBangunan::create($values)->fresh();
                        $gedungCacheBySatdik[$sid][] = $saved;
                        $stats['created']++;
                        $stats['modules']['gedungItems']['created']++;
                    }

                    $sName = $satdikNameMap[$sid] ?? $sid;
                    $upsertedGedungMap[$saved->id] = [
                        'id' => $saved->id,
                        'satdikId' => $sid,
                        'satdikName' => $sName,
                        'satdikShortName' => $sName,
                        'kampus' => $saved->kampus,
                        'jenisGedung' => $saved->jenis_gedung,
                        'jumlah' => (int) $saved->jumlah,
                        'namaGedung' => $saved->nama_gedung,
                        'jumlahLantai' => (int) $saved->jumlah_lantai,
                        'luasM2' => (float) $saved->luas_m2,
                    ];
                }

                return [
                    'buildings' => array_values($upsertedBuildingsMap),
                    'asramaSummary' => $updatedAsramaSummary,
                    'tambakUnits' => $formattedTambakUnits,
                    'tambakSummary' => $updatedTambakSummary,
                    'standarItems' => array_values($upsertedStandarMap),
                    'standarBidang' => $updatedStandarBidang,
                    'standarRekap' => $updatedStandarRekap,
                    'tanahParcels' => array_values($upsertedTanahMap),
                    'kapalVessels' => array_values($upsertedKapalMap),
                    'gedungItems' => array_values($upsertedGedungMap),
                    'stats' => $stats,
                ];
            });

            $totalProcessed = count($result['buildings'])
                + count($result['tambakUnits'])
                + count($result['standarItems'])
                + count($result['tanahParcels'])
                + count($result['kapalVessels'])
                + count($result['gedungItems']);

            $createdTotal = (int) ($result['stats']['created'] ?? 0);
            $updatedTotal = (int) ($result['stats']['updated'] ?? 0);

            return response()->json(array_merge([
                'status' => 'success',
                'message' => "Sinkronisasi Import Excel selesai: {$createdTotal} data baru ditambahkan, {$updatedTotal} data diperbarui (tanpa duplikasi).",
                'counts' => [
                    'buildings' => count($result['buildings']),
                    'tambakUnits' => count($result['tambakUnits']),
                    'standarItems' => count($result['standarItems']),
                    'tanahParcels' => count($result['tanahParcels']),
                    'kapalVessels' => count($result['kapalVessels']),
                    'gedungItems' => count($result['gedungItems']),
                    'created' => $createdTotal,
                    'updated' => $updatedTotal,
                    'total' => $totalProcessed,
                ],
            ], $result), $createdTotal > 0 ? 201 : 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transaksi import dibatalkan karena kesalahan database: ' . $e->getMessage(),
            ], 500);
        }
    }
}
