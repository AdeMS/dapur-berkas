<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Berkas\Test;

use AdeMS\Dapur\Berkas\KelolaBerkas;
use AdeMS\Dapur\Berkas\PemeriksaanBerkas;
use AdeMS\Dapur\Database\Periksa\Hasil;
use AdeMS\Dapur\Database\Periksa\KonteksPeriksa;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\NamaTabel as NamaTabelUser;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** `php dapur periksa`: folder Berkas Saya dan lokasi alias, pemilik alias, dan tempat sampah yang menumpuk. */
final class PemeriksaanBerkasTest extends TestCase
{
    private Bantu $b;

    protected function setUp(): void
    {
        $this->b = new Bantu();
    }

    protected function tearDown(): void
    {
        $this->b->hapus();
    }

    /** @return array<string, array{0: string, 1: ?string}> uraian => [status, saran] */
    private function periksa(KelolaBerkas $kelola, int $sekarang): array
    {
        $layanan = [KelolaBerkas::class => $kelola, DaftarUser::class => new DaftarUser($this->b->db, new NamaTabelUser('uji_'))];
        $c = new class ($layanan) implements ContainerInterface {
            /** @param array<string, object> $l */
            public function __construct(private array $l)
            {
            }

            public function get(string $id): mixed
            {
                return $this->l[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->l[$id]);
            }
        };
        $k = new KonteksPeriksa($this->b->folder, 'contoh.test', [], $this->b->folder . '/data', (int) filegroup($this->b->folder), 'uji', 'uji', [], $c);

        $hasil = [];
        foreach ((new PemeriksaanBerkas($sekarang))->periksa($k) as $h) {
            $hasil[$h->uraian] = [$h->status, $h->saran];
        }

        return $hasil;
    }

    public function testFolderPemilikDanSampah(): void
    {
        mkdir($this->b->folder . '/data', 02770);
        mkdir($this->b->folder . '/foto', 02770);
        $this->b->config = ['sampah_hari' => 30, 'lokasi' => [
            'foto'   => ['path' => $this->b->folder . '/foto', 'pemilik' => 'ade@contoh.test'],
            'arsip'  => ['path' => $this->b->folder . '/arsip', 'pemilik' => 'tidak@contoh.test'],
        ]];
        $kelola = $this->b->kelola();
        $ade    = $this->b->user['ade@contoh.test'];
        $f      = $kelola->simpanFile($ade, '', null, 'catatan.txt', $this->b->file());
        $kelola->buang($ade, $kelola->daftar->kode($f->kode) ?? $f);

        $hasil = $this->periksa($kelola, time());
        self::assertSame(Hasil::OK, $hasil[array_key_first($hasil)][0], 'folder Berkas Saya');
        self::assertStringStartsWith('data/berkas/ (Berkas Saya)', array_key_first($hasil));
        self::assertSame(Hasil::OK, array_values(array_filter($hasil, static fn ($v, $u): bool => str_starts_with($u, 'foto/ (lokasi foto)'), ARRAY_FILTER_USE_BOTH))[0][0]);
        self::assertSame(Hasil::GAGAL, $hasil['arsip/ (lokasi arsip) belum ada.'][0]);
        self::assertSame(Hasil::PERINGATAN, $hasil['Pemilik lokasi arsip belum terdaftar sebagai akun; lokasi itu tidak tampil untuk siapa pun.'][0]);
        self::assertArrayNotHasKey('Pemilik lokasi foto belum terdaftar sebagai akun; lokasi itu tidak tampil untuk siapa pun.', $hasil);
        self::assertSame(Hasil::OK, $hasil['tempat sampah bersih dari berkas yang lewat 30 hari'][0]);
        foreach (array_keys($hasil) as $uraian) {
            self::assertStringNotContainsString('@contoh.test', $uraian, 'email tidak ditampilkan');
            self::assertStringNotContainsString('catatan.txt', $uraian, 'nama berkas tidak ditampilkan');
        }

        // Lokasi yang bisa ditulis semua akun di server.
        chmod($this->b->folder . '/foto', 0777);
        self::assertSame(
            [Hasil::PERINGATAN, 'chgrp uji foto && chmod 2770 foto'],
            $this->periksa($kelola, time())['Folder lokasi foto bisa ditulis semua akun di server (izin 777); berkas di sana bisa diubah atau dihapus di luar website.'],
        );
        chmod($this->b->folder . '/foto', 02770);

        // 33 hari kemudian: lewat 30 hari + tenggang 2 hari.
        $hasil = $this->periksa($kelola, time() + 33 * 86400);
        self::assertSame([Hasil::PERINGATAN, 'php vendor/bin/dapur-berkas bersihkan --website=contoh.test'], $hasil['1 berkas di tempat sampah sudah lewat 30 hari tetapi belum dihapus.']);
    }
}
