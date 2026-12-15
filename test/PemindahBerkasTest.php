<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Berkas\Test;

use AdeMS\Dapur\Berkas\PemindahBerkas;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Gabung\KonteksGabung;
use AdeMS\Dapur\User\User;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

/** Berkas akun budi dipindah ke akun ade. */
final class PemindahBerkasTest extends TestCase
{
    private Bantu $b;
    private int $ade;
    private int $budi;
    private int $cici;

    protected function setUp(): void
    {
        $this->b = new Bantu();
        [$this->ade, $this->budi, $this->cici] = array_values($this->b->user);
        foreach ($this->b->user as $id) {
            $this->b->db->query('UPDATE uji_user SET kode = ? WHERE id = ?', [$this->b->kode($id), $id]);
        }
    }

    protected function tearDown(): void
    {
        $this->b->hapus();
    }

    private function konteks(): KonteksGabung
    {
        $daftar = new DaftarUser($this->b->db, new \AdeMS\Dapur\User\NamaTabel('uji_'));
        $ade    = $daftar->cariId($this->ade);
        $budi   = $daftar->cariId($this->budi);
        assert($ade instanceof User && $budi instanceof User);

        return new KonteksGabung($this->b->db, 'uji_', $ade, $budi, ['berkas' => $this->b->config]);
    }

    private function folder(int $user): string
    {
        return $this->b->folder . '/data/berkas/' . $this->b->kode($user);
    }

    public function testSemuaBerkasPindahKeSatuFolder(): void
    {
        $k    = $this->b->kelola();
        $foto = $k->simpanFile($this->budi, '', $k->folderSistem($this->budi, 'foto_profil', 'Foto Profil'), 'a.jpg', $this->b->file('foto'));
        $atas = $k->simpanFile($this->budi, '', null, 'b.txt', $this->b->file('atas'));
        $buang = $k->simpanFile($this->budi, '', null, 'c.txt', $this->b->file('sampah'));
        $k->buang($this->budi, $buang);
        $k->simpanFile($this->ade, '', null, 'b.txt', $this->b->file('milik ade'));
        $k->folderSistem($this->ade, 'foto_profil', 'Foto Profil');
        $k->bagikanKeEmail($this->budi, $atas, 'ade@contoh.test', 'baca');
        $k->bagikanKeEmail($this->budi, $atas, 'cici@contoh.test', 'tulis');

        $konteks = $this->konteks();
        $p       = new PemindahBerkas($this->b->folder);
        self::assertNull($p->alasanDitolak($konteks));
        self::assertSame(['3 berkas, ke folder "Berkas dari budi@contoh.test".'], $p->ringkasan($konteks));
        $p->pindah($konteks);

        $k    = $this->b->kelola();
        $atas = $k->daftar->kode($atas->kode);
        self::assertSame('Berkas Saya / Berkas dari budi@contoh.test / b.txt', $k->jalurTampil($atas));
        self::assertSame('atas', file_get_contents($k->jalurFisik($atas)));
        self::assertSame('foto', file_get_contents($k->jalurFisik($k->daftar->kode($foto->kode))));
        self::assertSame('milik ade', file_get_contents($this->folder($this->ade) . '/b.txt'));
        self::assertDirectoryDoesNotExist($this->folder($this->budi));
        self::assertDirectoryDoesNotExist($this->folder($this->ade) . '/Berkas dari budi@contoh.test/.sampah');
        self::assertSame(0, $konteks->jumlah('berkas', 'pemilik_id', $this->budi));
        self::assertSame(1, (int) $konteks->baris('SELECT COUNT(*) AS n FROM uji_berkas WHERE sistem IS NOT NULL')[0]['n']);

        // Berbagi ke akun lain tetap, berbagi kepada diri sendiri dibuang.
        self::assertSame([$this->cici], array_map(intval(...), array_column($konteks->baris('SELECT user_id FROM uji_berkas_bagi'), 'user_id')));

        // Isi tempat sampah tetap bisa dipulihkan.
        $pulih = $k->pulihkan($this->ade, $k->daftar->kode($buang->kode));
        self::assertSame('sampah', file_get_contents($k->jalurFisik($pulih)));
    }

    public function testDibatalkanMengembalikanFolder(): void
    {
        $k     = $this->b->kelola();
        $atas  = $k->simpanFile($this->budi, '', null, 'b.txt', $this->b->file('atas'));
        $buang = $k->simpanFile($this->budi, '', null, 'c.txt', $this->b->file('sampah'));
        $k->buang($this->budi, $buang);

        $konteks = $this->konteks();
        $koneksi = $this->b->db->getDriver()->getConnection();
        $koneksi->beginTransaction();
        (new PemindahBerkas($this->b->folder))->pindah($konteks);
        self::assertFileDoesNotExist($this->folder($this->budi) . '/b.txt');
        $koneksi->rollback();
        $konteks->batalkan();

        $k = $this->b->kelola();
        foreach ([$atas, $buang] as $x) {
            $x = $k->daftar->kode($x->kode);
            self::assertSame($this->budi, $x->pemilikId);
            self::assertFileExists($k->jalurFisik($x));
        }
    }

    public function testDitolakBilaFolderTidakAda(): void
    {
        $this->b->kelola()->simpanFile($this->budi, '', null, 'b.txt', $this->b->file());
        rename($this->folder($this->budi), $this->folder($this->budi) . '-hilang');
        self::assertStringContainsString('tidak ditemukan', (string) (new PemindahBerkas($this->b->folder))->alasanDitolak($this->konteks()));
    }
}
