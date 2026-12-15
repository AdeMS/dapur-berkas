<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Berkas;

use AdeMS\Dapur\User\Gabung\KonteksGabung;
use AdeMS\Dapur\User\Gabung\PemindahAkun;
use RuntimeException;

/**
 * Memindahkan berkas saat dua akun digabungkan (adems/dapur-user 2.15).
 *
 * Isi "Berkas Saya" akun B masuk ke satu folder baru di "Berkas Saya" akun A bernama "Berkas dari <email B>", sehingga
 * tidak ada nama yang bentrok dan folder fisiknya cukup dipindah sekali. Isi tempat sampah B pindah ke tempat sampah A.
 * Lokasi tambahan (alias) milik B tetap di tempatnya, karena email pemiliknya ikut pindah ke A. Kode berkas tidak
 * berubah, jadi tautan dan berbagi yang sudah ada tetap berlaku. Kuota A tidak bertambah.
 */
final class PemindahBerkas implements PemindahAkun
{
    /** @param string|null $folderInti untuk uji; null = folder inti Dapur */
    public function __construct(private readonly ?string $folderInti = null)
    {
    }

    public function nama(): string
    {
        return 'Berkas';
    }

    public function tabel(): array
    {
        return ['berkas', 'berkas_bagi', 'berkas_kuota'];
    }

    public function alasanDitolak(KonteksGabung $k): ?string
    {
        if ($k->jumlah('berkas', 'pemilik_id', $k->b->id) === 0) {
            return null;
        }

        foreach ([$k->a, $k->b] as $user) {
            if (preg_match('/^[0-9A-Za-z]{22}$/', $user->kode) !== 1) {
                return 'Berkas belum bisa dipindah: kode akun belum dibuat. Jalankan php dapur pasang dari folder inti Dapur.';
            }
        }

        $folder = $this->folder($k);
        if (is_dir($folder . '/' . $k->b->kode)) {
            return is_writable($folder) && is_writable($folder . '/' . $k->b->kode) && (! is_dir($folder . '/' . $k->a->kode) || is_writable($folder . '/' . $k->a->kode))
                ? null
                : 'Berkas belum bisa dipindah: folder berkas tidak bisa ditulis oleh akun sistem yang menjalankan penggabungan.';
        }

        return $k->baris('SELECT 1 AS ada FROM ' . $k->tabel('berkas') . " WHERE pemilik_id = ? AND lokasi = '' AND folder = 0 LIMIT 1", [$k->b->id]) === []
            ? null
            : 'Berkas akun itu tercatat di database, tetapi foldernya tidak ditemukan di server. Hubungi admin server.';
    }

    public function ringkasan(KonteksGabung $k): array
    {
        $n = (int) $k->baris('SELECT COUNT(*) AS n FROM ' . $k->tabel('berkas') . ' WHERE pemilik_id = ? AND folder = 0', [$k->b->id])[0]['n'];

        return $n === 0 ? [] : ["{$n} berkas, ke folder \"" . self::namaFolder($k) . '".'];
    }

    public function pindah(KonteksGabung $k): void
    {
        $berkas = $k->tabel('berkas');
        $sampah = $k->baris("SELECT id, sampah_jalur FROM {$berkas} WHERE pemilik_id = ? AND lokasi = '' AND sampah_jalur IS NOT NULL", [$k->b->id]);
        $atas   = $k->baris("SELECT id FROM {$berkas} WHERE pemilik_id = ? AND lokasi = '' AND induk_id IS NULL AND sampah_jalur IS NULL", [$k->b->id]);
        $folder = $atas === [] ? null : $this->buatFolder($k);

        if ($folder !== null) {
            // Termasuk folder asal isi sampah yang ada di paling atas: bila dipulihkan, kembali ke folder baru ini.
            $k->jalankan("UPDATE {$berkas} SET induk_id = ? WHERE pemilik_id = ? AND lokasi = '' AND induk_id IS NULL", [$folder['id'], $k->b->id]);
        }
        // Folder sistem B (Foto Profil) menjadi folder biasa: setiap akun hanya punya satu.
        $k->jalankan("UPDATE {$berkas} SET sistem = NULL WHERE pemilik_id = ?", [$k->b->id]);
        $k->ganti('berkas', 'pemilik_id');
        $k->ganti('berkas_riwayat', 'pemilik_id');
        $k->ganti('berkas_riwayat', 'pelaku_id');
        $this->pindahBagi($k);

        if ($k->jumlah('berkas_kuota', 'user_id', $k->a->id) === 0) {
            $k->ganti('berkas_kuota', 'user_id');
        } else {
            $k->jalankan('DELETE FROM ' . $k->tabel('berkas_kuota') . ' WHERE user_id = ?', [$k->b->id]);
        }

        $this->pindahFisik($k, $folder['nama'] ?? null, array_column($sampah, 'sampah_jalur'));
    }

    private function folder(KonteksGabung $k): string
    {
        $config = $k->config['berkas'] ?? [];

        return (new Pengaturan(is_array($config) ? $config : [], $this->folderInti))->folder;
    }

    private static function namaFolder(KonteksGabung $k): string
    {
        return NamaBerkas::bersihkan('Berkas dari ' . $k->b->email);
    }

    /** @return array{id: int, nama: string} folder baru di "Berkas Saya" A */
    private function buatFolder(KonteksGabung $k): array
    {
        $daftar = new DaftarBerkas($k->db, new NamaTabel($k->awalan));
        $nama   = self::namaFolder($k);
        for ($n = 2; $daftar->namaDipakai($k->a->id, '', null, $nama) || file_exists($this->folder($k) . '/' . $k->a->kode . '/' . $nama); $n++) {
            $nama = NamaBerkas::berikutnya(self::namaFolder($k), $n, true);
        }

        return ['id' => $daftar->tambah($k->a->id, '', null, true, $nama, 0, null)->id, 'nama' => $nama];
    }

    private function pindahBagi(KonteksGabung $k): void
    {
        $bagi   = $k->tabel('berkas_bagi');
        $berkas = $k->tabel('berkas');
        $k->ganti('berkas_bagi', 'dibuat_oleh');

        $milikA = array_column($k->baris("SELECT berkas_id, hak FROM {$bagi} WHERE user_id = ?", [$k->a->id]), 'hak', 'berkas_id');
        foreach ($k->baris("SELECT id, berkas_id FROM {$bagi} WHERE user_id = ?", [$k->b->id]) as $x) {
            if (isset($milikA[$x['berkas_id']])) {
                // Dibagikan ke kedua akun: hak milik A yang dipakai.
                $k->jalankan("DELETE FROM {$bagi} WHERE id = ?", [$x['id']]);
            }
        }
        $k->ganti('berkas_bagi', 'user_id');
        // Berkas yang dulu dibagikan antara kedua akun kini milik A sendiri.
        $k->jalankan("DELETE FROM {$bagi} WHERE user_id = ? AND berkas_id IN (SELECT id FROM {$berkas} WHERE pemilik_id = ?)", [$k->a->id, $k->a->id]);
    }

    /** @param list<string> $sampah jalur relatif isi tempat sampah B */
    private function pindahFisik(KonteksGabung $k, ?string $folderBaru, array $sampah): void
    {
        $dari = $this->folder($k) . '/' . $k->b->kode;
        $ke   = $this->folder($k) . '/' . $k->a->kode;
        if (! is_dir($dari)) {
            return;
        }

        if ($sampah !== []) {
            KelolaBerkas::buatFolderFisik($ke . '/' . KelolaBerkas::FOLDER_SAMPAH);
        }
        foreach ($sampah as $jalur) {
            // Nama di folder sampah = nomor berkas, jadi tidak pernah bentrok.
            if (file_exists($dari . '/' . $jalur)) {
                self::ubahLetak($k, $dari . '/' . $jalur, $ke . '/' . $jalur);
            }
        }
        if ($folderBaru !== null) {
            KelolaBerkas::buatFolderFisik($ke);
            self::ubahLetak($k, $dari, $ke . '/' . $folderBaru);
            // Folder sampah B yang kini kosong tidak perlu ikut tampil di folder baru.
            $sisa = $ke . '/' . $folderBaru . '/' . KelolaBerkas::FOLDER_SAMPAH;
            if (is_dir($sisa) && @rmdir($sisa)) {
                $k->bilaBatal(static fn () => KelolaBerkas::buatFolderFisik($sisa));
            }
        }
    }

    private static function ubahLetak(KonteksGabung $k, string $dari, string $ke): void
    {
        if (! @rename($dari, $ke)) {
            throw new RuntimeException('Folder berkas tidak bisa dipindah. Tidak ada yang diubah.');
        }
        $k->bilaBatal(static function () use ($dari, $ke): void {
            if (! @rename($ke, $dari)) {
                throw new RuntimeException("{$ke} tidak bisa dikembalikan ke {$dari}");
            }
        });
    }
}
