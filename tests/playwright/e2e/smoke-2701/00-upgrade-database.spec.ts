import { test, expect } from '@playwright/test';
import { execFileSync } from 'child_process';
import fs from 'fs';
import path from 'path';

/**
 * Upgrade database. Nama berawalan `00-` supaya jalan PERTAMA (workers: 1, urut nama berkas): spec lain
 * berjalan di atas database yang sudah ter-upgrade.
 *
 * Kenapa dipicu eksplisit lewat `database/migrasi_db_cri`: sejak 2708 upgrade otomatis DILEWATI saat
 * environment `testing` (MY_Controller dan MigrationCheckAction), jadi smoke bisa hijau tanpa pernah
 * menjalankan migrasi. Halaman itu butuh `kode_desa` terisi (identitas rekaan di akhir seed-2701.sql).
 * Jalur upgrade OTOMATIS di luar mode `testing` TIDAK diuji di sini.
 *
 * Versi yang cocok saja tidak cukup: migrasi bisa menelan galat database, hanya mencatatnya di log, lalu
 * tetap melapor berhasil (mis. foreign key `dokumen.id_kelompok` pada 2702). Karena itu log diperiksa juga.
 */
const root = path.resolve(__dirname, '../../../..');

function sql(query: string): string {
    return execFileSync(
        process.env.PLAYWRIGHT_MYSQL_BIN || 'mysql',
        [
            '--protocol=TCP',
            '-h', process.env.PLAYWRIGHT_DB_HOST || '127.0.0.1',
            '-P', process.env.PLAYWRIGHT_DB_PORT || '3306',
            '-u', process.env.PLAYWRIGHT_DB_USERNAME || 'root',
            '-N',
            process.env.PLAYWRIGHT_DB_DATABASE || 'opensid_playwright_umum',
            '-e', query,
        ],
        { env: { ...process.env, MYSQL_PWD: process.env.PLAYWRIGHT_DB_PASSWORD || '' } },
    ).toString().trim();
}

/** Nilai define() versi milik tree yang diuji (letak helper berbeda sejak 2708). */
function konstanta(nama: string): string {
    for (const berkas of ['app/Helpers/opensid_helper.php', 'donjo-app/helpers/opensid_helper.php']) {
        const lengkap = path.join(root, berkas);
        if (!fs.existsSync(lengkap)) {
            continue;
        }
        const cocok = fs.readFileSync(lengkap, 'utf8').match(new RegExp(`define\\('${nama}',\\s*'([^']+)'\\)`));
        if (cocok) {
            return cocok[1];
        }
    }
    throw new Error(`define('${nama}') tidak ditemukan`);
}

/** Seluruh log aplikasi: upgrade otomatis (2701–2707) bisa sudah jalan sejak permintaan pertama ke server. */
function galatDatabaseDiLog(): string[] {
    const dir = path.join(root, 'storage/logs');
    if (!fs.existsSync(dir)) {
        return [];
    }
    return fs.readdirSync(dir)
        .filter((nama) => nama.endsWith('.log'))
        .flatMap((nama) => fs.readFileSync(path.join(dir, nama), 'utf8').split('\n'))
        .filter((baris) => /\.ERROR\b.*SQLSTATE/.test(baris))
        .map((baris) => baris.slice(0, 400));
}

test('upgrade database berjalan sampai versi tree ini tanpa galat database', async ({ page }) => {
    test.setTimeout(600_000);

    expect(
        sql("SELECT kode_desa FROM config LIMIT 1"),
        'kode_desa kosong: halaman upgrade akan dialihkan ke Identitas Desa (muat ulang seed-2701.sql)',
    ).not.toBe('');

    await page.goto('/index.php/siteman');
    await page.getByPlaceholder('Nama pengguna').fill(process.env.PLAYWRIGHT_AUTH_USERNAME || 'admin');
    await page.getByPlaceholder('Kata sandi').fill(process.env.PLAYWRIGHT_AUTH_PASSWORD || 'Admin$123');
    await page.getByRole('button', { name: 'Masuk' }).first().click();
    await expect(page.getByPlaceholder('Nama pengguna')).toHaveCount(0);

    const respons = await page.request.get('/index.php/database/migrasi_db_cri', { timeout: 590_000 });
    const isi = await respons.text();
    expect(isi, `upgrade tidak melapor berhasil (HTTP ${respons.status()})`).toContain('Proses migrasi database telah berhasil');

    const [tahun, bulan] = [konstanta('VERSION').slice(0, 2), konstanta('VERSION').slice(2, 4)];
    expect(sql("SELECT value FROM setting_aplikasi WHERE `key`='current_version' LIMIT 1")).toBe(`${tahun}.${bulan}`);
    expect(
        Number(sql(`SELECT COUNT(*) FROM migrasi WHERE versi_database='${konstanta('VERSI_DATABASE')}'`)),
        `marka migrasi ${konstanta('VERSI_DATABASE')} tidak tercatat`,
    ).toBeGreaterThan(0);

    expect(galatDatabaseDiLog(), 'galat database di log aplikasi').toEqual([]);
});
