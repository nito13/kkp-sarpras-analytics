<?php

namespace Tests\Feature;

use Tests\TestCase;

class SarprasApiTest extends TestCase
{
    public function test_spa_home_page_renders_blade_shell(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('window.__LOGO_KKP', false);
        $response->assertSee('assets/app.js', false);
        $response->assertSee('assets/vendor/core-bundle.min.js', false);
    }

    public function test_monitoring_health_and_diagnostic_endpoints(): void
    {
        $health = $this->getJson('/api/health');
        $health->assertStatus(200)
            ->assertJson([
                'status' => 'connected',
                'success' => true,
            ])
            ->assertJsonStructure(['framework', 'database', 'counts' => ['satdik', 'users', 'asramaGedung', 'standarItems']]);

        // Legacy alias
        $this->getJson('/Monitoring/health.php')
            ->assertStatus(200)
            ->assertJson(['status' => 'connected', 'success' => true]);

        $diag = $this->getJson('/api/diagnostic');
        $diag->assertStatus(200)
            ->assertJsonPath('database.status', 'connected');
    }

    public function test_satdik_endpoint_returns_campuses(): void
    {
        $res = $this->getJson('/api/satdik');
        $res->assertStatus(200)
            ->assertJson(['status' => 'success']);
        $this->assertGreaterThanOrEqual(18, $res->json('total'));
        $this->assertCount($res->json('total'), $res->json('data'));

        // Legacy alias
        $legacy = $this->getJson('/APIs/satdik.php');
        $legacy->assertStatus(200)
            ->assertJson(['status' => 'success', 'total' => $res->json('total')]);
    }

    public function test_auth_login_and_admin_user_management(): void
    {
        // Login with administrator credentials
        $login = $this->postJson('/APIs/auth.php', [
            'identifier' => 'administrator@kkp.go.id',
            'password' => 'administrator',
        ]);

        $login->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'message' => 'Login berhasil',
            ])
            ->assertJsonPath('user.id', 'USR-ADMIN')
            ->assertCookie('kkp_sarpras_active');

        // Unauthorized GET users
        $this->getJson('/api/users')->assertStatus(403);

        // Authorized GET users via admin headers
        $headers = [
            'X-Actor-Role' => 'administrator',
            'X-Actor-Id' => 'USR-ADMIN',
        ];
        $list = $this->withHeaders($headers)->getJson('/api/users');
        $list->assertStatus(200)->assertJson(['status' => 'success']);

        // Create, update, delete test user
        $testEmail = 'test.laravel.' . time() . '@kkp.go.id';
        $created = $this->withHeaders($headers)->postJson('/api/users', [
            'name' => 'Penguji Migrasi Laravel',
            'email' => $testEmail,
            'password' => 'rahasia123',
            'role' => 'operator_kampus',
            'accessibleSatdik' => 'poltek-aup',
        ]);
        $created->assertStatus(201)->assertJsonPath('user.email', $testEmail);
        $userId = $created->json('user.id');

        try {
            $updated = $this->withHeaders($headers)->putJson('/api/users/' . $userId, [
                'name' => 'Penguji Migrasi Updated',
            ]);
            $updated->assertStatus(200)->assertJsonPath('user.name', 'Penguji Migrasi Updated');
        } finally {
            $this->withHeaders($headers)->deleteJson('/api/users/' . $userId)->assertStatus(200);
        }
    }

    public function test_asrama_crud_and_rekap_recalculation(): void
    {
        $get = $this->getJson('/api/asrama');
        $get->assertStatus(200)
            ->assertJson(['status' => 'success'])
            ->assertJsonStructure(['meta', 'summary', 'buildings']);

        $create = $this->postJson('/api/asrama', [
            'satdikId' => 'poltek-aup',
            'nama' => 'Asrama Uji Laravel',
            'kampus' => 'Kampus Jakarta',
            'peruntukan' => 'Putra',
            'jumlahKamar' => 10,
            'luasM2' => 160,
            'kapasitas' => 40,
            'status' => 'Digunakan',
        ]);
        $create->assertStatus(201)->assertJsonPath('data.nama', 'Asrama Uji Laravel');
        $id = $create->json('data.id');

        try {
            $this->putJson('/APIs/asrama.php?id=' . $id, [
                'nama' => 'Asrama Uji Laravel Updated',
                'jumlahKamar' => 12,
            ])->assertStatus(200)->assertJsonPath('data.jumlahKamar', 12);
        } finally {
            $this->deleteJson('/APIs/asrama.php?id=' . $id)->assertStatus(200);
        }
    }

    public function test_gedung_kapal_tanah_tambak_and_standar_endpoints(): void
    {
        // Gedung CRUD
        $g = $this->postJson('/api/gedung', [
            'satdikId' => 'poltek-aup',
            'namaGedung' => 'Gedung Uji Laravel',
            'jumlahLantai' => 3,
            'luasM2' => 500,
        ]);
        $g->assertStatus(201);
        $gId = $g->json('data.id');
        try {
            $this->getJson('/api/gedung?satdik_id=poltek-aup')->assertStatus(200)->assertJson(['status' => 'success']);
            $this->putJson('/api/gedung/' . $gId, ['luasM2' => 550])->assertStatus(200)->assertJsonPath('data.luasM2', 550);
        } finally {
            $this->deleteJson('/api/gedung/' . $gId)->assertStatus(200);
        }

        // Kapal CRUD
        $k = $this->postJson('/api/kapal', [
            'satdikId' => 'poltek-kp-bitung',
            'namaKapal' => 'KM Uji Laravel',
            'tonageGt' => 75,
        ]);
        $k->assertStatus(201);
        $kId = $k->json('data.id');
        try {
            $this->getJson('/APIs/kapal.php')->assertStatus(200);
            $this->putJson('/api/kapal/' . $kId, ['tonageGt' => 80])->assertStatus(200)->assertJsonPath('data.tonageGt', 80);
        } finally {
            $this->deleteJson('/api/kapal/' . $kId)->assertStatus(200);
        }

        // Tanah CRUD
        $t = $this->postJson('/api/tanah', [
            'satdikId' => 'poltek-aup',
            'namaBidang' => 'Bidang Tanah Uji Laravel',
            'luasM2' => 10000,
        ]);
        $t->assertStatus(201)->assertJsonPath('data.luasHa', 1);
        $tId = $t->json('data.id');
        try {
            $this->getJson('/APIs/tanah.php')->assertStatus(200);
            $this->putJson('/api/tanah/' . $tId, ['luasM2' => 20000])->assertStatus(200)->assertJsonPath('data.luasHa', 2);
        } finally {
            $this->deleteJson('/api/tanah/' . $tId)->assertStatus(200);
        }

        // Tambak GET + CRUD
        $this->getJson('/api/tambak-kolam')->assertStatus(200)->assertJson(['status' => 'success']);
        $tb = $this->postJson('/api/tambak-kolam', [
            'satdikId' => 'poltek-aup',
            'nama' => 'Tambak Uji Laravel',
            'jenis' => 'Tambak',
            'luasM2' => 2500,
        ]);
        $tb->assertStatus(201);
        $tbId = $tb->json('data.unit.id');
        try {
            $this->putJson('/api/tambak-kolam', [
                'id' => $tbId,
                'luasM2' => 3000,
            ])->assertStatus(200);
        } finally {
            $this->deleteJson('/api/tambak-kolam?id=' . $tbId)->assertStatus(200);
        }

        // Standar Sarpras summary + CRUD B/RR/RB/JML (RB tetap dihitung memenuhi kuantitas)
        $this->getJson('/api/standar-sarpras?mode=summary')
            ->assertStatus(200)
            ->assertJson(['status' => 'success'])
            ->assertJsonStructure(['meta', 'bidang', 'rekap']);

        $stdCreate = $this->postJson('/api/standar-sarpras', [
            'bidangId' => 'konservasi_ekowisata',
            'sec' => 'B',
            'subSec' => 'B.2',
            'grpCode' => 'B.2.1',
            'grpName' => 'WORKSHOP SELAM',
            'subGrp' => 'a. Ruang Penyimpanan Alat Selam — B. Peralatan',
            'no' => '99',
            'nama' => 'Alat Uji Konservasi B-RR-RB',
            'stdVol' => 5,
            'satuan' => 'Unit',
            'realDetail' => [
                'akkp-wakatobi' => ['b' => 2, 'rr' => 2, 'rb' => 1],
            ],
            'ket' => 'Uji otomatis JML = B + RR + RB',
        ]);
        $stdCreate->assertStatus(201);
        $stdId = $stdCreate->json('data.id');
        $this->assertSame(5, $stdCreate->json('data.real.akkp-wakatobi'));
        $this->assertSame(2, $stdCreate->json('data.realDetail.akkp-wakatobi.b'));
        $this->assertSame(2, $stdCreate->json('data.realDetail.akkp-wakatobi.rr'));
        $this->assertSame(1, $stdCreate->json('data.realDetail.akkp-wakatobi.rb'));
        $this->assertSame(5, $stdCreate->json('data.realDetail.akkp-wakatobi.jml'));

        try {
            $stdUpd = $this->putJson('/api/standar-sarpras', [
                'id' => $stdId,
                'realDetail' => [
                    'akkp-wakatobi' => ['b' => 3, 'rr' => 1, 'rb' => 2],
                ],
            ]);
            $stdUpd->assertStatus(200);
            $this->assertSame(6, $stdUpd->json('data.real.akkp-wakatobi'));
            $this->assertSame(6, $stdUpd->json('data.realDetail.akkp-wakatobi.jml'));
        } finally {
            $this->deleteJson('/api/standar-sarpras?id=' . $stdId)->assertStatus(200);
        }
    }

    public function test_audit_logs_bulk_import_assets_and_doc_gateway(): void
    {
        // Audit logs
        $this->getJson('/api/audit-logs')->assertStatus(200)->assertJsonStructure(['status', 'stats', 'data']);

        // Bulk import GET status + POST Smart Upsert Anti-Doubel (2x import nama yang sama tidak menjadi doubel)
        $this->getJson('/api/bulk-import')->assertStatus(200)->assertJson(['ready' => true, 'mode' => 'smart_upsert']);

        $impPayload1 = [
            'buildings' => [
                ['satdikId' => 'poltek-aup', 'kampus' => 'Kampus Jakarta', 'nama' => 'Asrama Uji Anti Doubel', 'jumlahKamar' => 10, 'luasM2' => 200],
            ],
            'tambakUnits' => [
                ['satdikId' => 'poltek-aup', 'nama' => 'Tambak Uji Anti Doubel', 'jenis' => 'Tambak', 'luasM2' => 1200],
            ],
            'standarItems' => [
                [
                    'bidangId' => 'konservasi_ekowisata',
                    'sec' => 'B',
                    'grpCode' => 'B.2.99',
                    'grpName' => 'LAB UJI ANTI DOUBEL',
                    'subGrp' => 'a. Ruang Uji — B. Peralatan',
                    'no' => '1',
                    'nama' => 'Alat Selam Uji Anti Doubel',
                    'stdVol' => 10,
                    'satuan' => 'Unit',
                    'realDetail' => ['akkp-wakatobi' => ['b' => 4, 'rr' => 1, 'rb' => 0]],
                ],
            ],
            'gedungItems' => [
                ['satdikId' => 'poltek-aup', 'kampus' => 'Kampus Jakarta', 'namaGedung' => 'Gedung Kuliah Uji Anti Doubel', 'jumlahLantai' => 2, 'luasM2' => 600],
            ],
        ];

        $imp1 = $this->postJson('/api/bulk-import', $impPayload1);
        $imp1->assertStatus(201);
        $asrId = $imp1->json('buildings.0.id');
        $tbkId = $imp1->json('tambakUnits.0.id');
        $stdImpId = $imp1->json('standarItems.0.id');
        $gdgId = $imp1->json('gedungItems.0.id');

        try {
            // Import ke-2 dengan identitas sama namun angka diperbarui -> harus UPDATE (0 created, 4 updated) & ID tetap sama
            $impPayload2 = $impPayload1;
            $impPayload2['buildings'][0]['jumlahKamar'] = 14;
            $impPayload2['tambakUnits'][0]['luasM2'] = 1500;
            $impPayload2['standarItems'][0]['realDetail'] = ['akkp-wakatobi' => ['b' => 6, 'rr' => 2, 'rb' => 1]];
            $impPayload2['gedungItems'][0]['luasM2'] = 750;

            $imp2 = $this->postJson('/api/bulk-import', $impPayload2);
            $imp2->assertStatus(200);
            $this->assertSame(0, $imp2->json('counts.created'));
            $this->assertSame(4, $imp2->json('counts.updated'));
            $this->assertSame($asrId, $imp2->json('buildings.0.id'));
            $this->assertSame($tbkId, $imp2->json('tambakUnits.0.id'));
            $this->assertSame($stdImpId, $imp2->json('standarItems.0.id'));
            $this->assertSame(9, $imp2->json('standarItems.0.real.akkp-wakatobi'));
            $this->assertSame($gdgId, $imp2->json('gedungItems.0.id'));

            // Verifikasi Catatan per Politeknik/Satdik terpisah (tidak saling menimpa antar kampus)
            $multiNoteItem = $this->postJson('/api/standar-sarpras', [
                'bidangId' => 'permesinan_kapal',
                'sec' => 'A',
                'grpCode' => 'A.99',
                'grpName' => 'BENGKEL UJI CATATAN SATDIK',
                'nama' => 'Mesin Uji Catatan Terpisah Antar Politeknik',
                'stdVol' => 2,
                'satuan' => 'Unit',
                'realDetail' => [
                    'poltek-aup' => ['b' => 2, 'rr' => 0, 'rb' => 0, 'ket' => 'Catatan khusus Poltek AUP Jakarta'],
                    'poltek-kp-bitung' => ['b' => 1, 'rr' => 1, 'rb' => 0, 'ket' => 'Catatan khusus PKP Bitung'],
                ],
            ]);
            $multiNoteItem->assertStatus(201);
            $multiNoteId = $multiNoteItem->json('data.id');
            try {
                $this->assertSame('Catatan khusus Poltek AUP Jakarta', $multiNoteItem->json('data.ketMap.poltek-aup'));
                $this->assertSame('Catatan khusus PKP Bitung', $multiNoteItem->json('data.ketMap.poltek-kp-bitung'));

                // Import pembaruan dari PKP Kupang tidak boleh menghapus catatan Poltek AUP maupun PKP Bitung
                $impKupang = $this->postJson('/api/bulk-import', [
                    'standarItems' => [[
                        'id' => $multiNoteId,
                        'bidangId' => 'permesinan_kapal',
                        'sec' => 'A',
                        'grpCode' => 'A.99',
                        'grpName' => 'BENGKEL UJI CATATAN SATDIK',
                        'nama' => 'Mesin Uji Catatan Terpisah Antar Politeknik',
                        'stdVol' => 2,
                        'satuan' => 'Unit',
                        'realDetail' => ['poltek-kp-kupang' => ['b' => 1, 'rr' => 0, 'rb' => 1]],
                        'ket' => 'Catatan khusus PKP Kupang',
                    ]],
                ]);
                $impKupang->assertStatus(200);
                $this->assertSame('Catatan khusus Poltek AUP Jakarta', $impKupang->json('standarItems.0.ketMap.poltek-aup'));
                $this->assertSame('Catatan khusus PKP Bitung', $impKupang->json('standarItems.0.ketMap.poltek-kp-bitung'));
                $this->assertSame('Catatan khusus PKP Kupang', $impKupang->json('standarItems.0.ketMap.poltek-kp-kupang'));
                $this->assertSame('', (string) $impKupang->json('standarItems.0.ket'));
            } finally {
                if ($multiNoteId) {
                    $this->deleteJson('/api/standar-sarpras?id=' . $multiNoteId);
                }
            }
        } finally {
            if ($asrId) {
                $this->deleteJson('/api/asrama?id=' . $asrId);
            }
            if ($tbkId) {
                $this->deleteJson('/api/tambak-kolam?id=' . $tbkId);
            }
            if ($stdImpId) {
                $this->deleteJson('/api/standar-sarpras?id=' . $stdImpId);
            }
            if ($gdgId) {
                $this->deleteJson('/api/gedung?id=' . $gdgId);
            }
        }

        // Deprecated assets endpoint
        $this->getJson('/APIs/assets.php')->assertStatus(200)->assertJson(['total' => 0]);
        $this->postJson('/APIs/assets.php', [])->assertStatus(410);

        // Document gateway: unauthenticated -> 403
        $this->get('/APIs/doc.php?ref=poltek-aup')->assertStatus(403);

        // Document gateway: authenticated via cookie -> 302 redirect
        $this->withUnencryptedCookie('kkp_sarpras_client', '1')
            ->get('/APIs/doc.php?ref=poltek-aup')
            ->assertStatus(302);
    }
}
