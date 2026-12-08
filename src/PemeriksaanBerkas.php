<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Berkas;

use AdeMS\Dapur\Database\Periksa\FolderData;
use AdeMS\Dapur\Database\Periksa\Hasil;
use AdeMS\Dapur\Database\Periksa\IzinBerkas;
use AdeMS\Dapur\Database\Periksa\KonteksPeriksa;
use AdeMS\Dapur\Database\Periksa\Pemeriksaan;
use AdeMS\Dapur\User\DaftarUser;
use Throwable;

/**
 * Pemeriksaan Berkas untuk `php dapur periksa` (adems/dapur-database 1.3): folder Berkas Saya dan folder lokasi alias
 * bisa ditulis web server (lokasi alias tidak boleh bisa ditulis semua akun di server), pemilik lokasi alias terdaftar
 * sebagai akun, tempat sampah tidak menumpuk melewati batas umurnya, dan ekstensi gambar tersedia. Tidak menampilkan
 * email atau nama berkas. Hanya membaca.
 */
final class PemeriksaanBerkas implements Pemeriksaan
{
    public const BAGIAN = 'Berkas';

    /** Sampah boleh tertinggal sekian hari melewati batas umurnya sebelum dilaporkan (dibersihkan sambil jalan). */
    public const HARI_TENGGANG = 2;

    public function __construct(private readonly ?int $sekarang = null)
    {
    }

    public function periksa(KonteksPeriksa $k): iterable
    {
        $c = $k->container;
        if ($c === null || ! $c->has(KelolaBerkas::class)) {
            return;
        }
        $kelola = $c->get(KelolaBerkas::class);
        $atur   = $kelola->pengaturan;

        yield FolderData::periksa($k, self::BAGIAN, $atur->folder, false, 'Berkas Saya');

        $user = $c->has(DaftarUser::class) ? $c->get(DaftarUser::class) : null;
        foreach ($atur->lokasi as $alias => $lokasi) {
            yield FolderData::periksa($k, self::BAGIAN, $lokasi['path'], true, "lokasi {$alias}");
            $mode = is_dir($lokasi['path']) ? @fileperms($lokasi['path']) : false;
            if ($mode !== false && ($mode & 0o002) !== 0) {
                $f = $k->pendek($lokasi['path']);
                yield Hasil::peringatan(
                    self::BAGIAN,
                    "Folder lokasi {$alias} bisa ditulis semua akun di server (izin " . IzinBerkas::teks($lokasi['path']) . '); berkas di sana bisa diubah atau dihapus di luar website.',
                    "chgrp {$k->namaGrupWeb} {$f} && chmod 2770 {$f}",
                );
            }
            try {
                $adaPemilik = $user === null || $user->cariEmail($lokasi['pemilik']) !== null;
            } catch (Throwable) {
                $adaPemilik = true; // Database tidak terjangkau: sudah dilaporkan pemeriksaan database.
            }
            if (! $adaPemilik) {
                yield Hasil::peringatan(
                    self::BAGIAN,
                    "Pemilik lokasi {$alias} belum terdaftar sebagai akun; lokasi itu tidak tampil untuk siapa pun.",
                    "periksa 'berkas' => ['lokasi' => ['{$alias}' => ['pemilik' => ...]]]",
                );
            }
        }

        try {
            $tersedia = $kelola->daftar->tersedia();
        } catch (Throwable) {
            $tersedia = false;
        }
        if ($tersedia) {
            try {
                $batas = gmdate('Y-m-d H:i:s', ($this->sekarang ?? time()) - ($atur->sampahHari + self::HARI_TENGGANG) * 86400);
                $lama  = count($kelola->daftar->sampahKedaluwarsa($batas, 1000));
                yield $lama > 0
                    ? Hasil::peringatan(
                        self::BAGIAN,
                        "{$lama} berkas di tempat sampah sudah lewat {$atur->sampahHari} hari tetapi belum dihapus.",
                        'php vendor/bin/dapur-berkas bersihkan' . $k->opsiWebsite(),
                    )
                    : Hasil::ok(self::BAGIAN, "tempat sampah bersih dari berkas yang lewat {$atur->sampahHari} hari");
            } catch (Throwable $e) {
                yield Hasil::peringatan(self::BAGIAN, 'Tempat sampah tidak bisa diperiksa: ' . trim((string) preg_replace('/\s+/', ' ', $e->getMessage())));
            }
        }

        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            yield Hasil::peringatan(self::BAGIAN, 'Ekstensi PHP gd (dengan WebP) tidak ada; gambar kecil tidak dibuat dan foto di tautan publik tidak dibersihkan dari data lokasi (EXIF).', 'pasang ekstensi gd untuk PHP web server');
        }
        if (! class_exists(\Normalizer::class)) {
            yield Hasil::peringatan(self::BAGIAN, 'Ekstensi PHP intl tidak ada; nama berkas beraksen tidak disamakan penulisannya.', 'pasang ekstensi intl untuk PHP web server');
        }
    }
}
