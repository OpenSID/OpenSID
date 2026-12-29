<?php

/*
 *
 * File ini bagian dari:
 *
 * OpenSID
 *
 * Sistem informasi desa sumber terbuka untuk memajukan desa
 *
 * Aplikasi dan source code ini dirilis berdasarkan lisensi GPL V3
 *
 * Hak Cipta 2009 - 2015 Combine Resource Institution (http://lumbungkomunitas.net/)
 * Hak Cipta 2016 - 2026 Perkumpulan Desa Digital Terbuka (https://opendesa.id)
 *
 * Dengan ini diberikan izin, secara gratis, kepada siapa pun yang mendapatkan salinan
 * dari perangkat lunak ini dan file dokumentasi terkait ("Aplikasi Ini"), untuk diperlakukan
 * tanpa batasan, termasuk hak untuk menggunakan, menyalin, mengubah dan/atau mendistribusikan,
 * asal tunduk pada syarat berikut:
 *
 * Pemberitahuan hak cipta di atas dan pemberitahuan izin ini harus disertakan dalam
 * setiap salinan atau bagian penting Aplikasi Ini. Barang siapa yang menghapus atau menghilangkan
 * pemberitahuan ini melanggar ketentuan lisensi Aplikasi Ini.
 *
 * PERANGKAT LUNAK INI DISEDIAKAN "SEBAGAIMANA ADANYA", TANPA JAMINAN APA PUN, BAIK TERSURAT MAUPUN
 * TERSIRAT. PENULIS ATAU PEMEGANG HAK CIPTA SAMA SEKALI TIDAK BERTANGGUNG JAWAB ATAS KLAIM, KERUSAKAN ATAU
 * KEWAJIBAN APAPUN ATAS PENGGUNAAN ATAU LAINNYA TERKAIT APLIKASI INI.
 *
 * @package   OpenSID
 * @author    Tim Pengembang OpenDesa
 * @copyright Hak Cipta 2009 - 2015 Combine Resource Institution (http://lumbungkomunitas.net/)
 * @copyright Hak Cipta 2016 - 2026 Perkumpulan Desa Digital Terbuka (https://opendesa.id)
 * @license   http://www.gnu.org/licenses/gpl.html GPL V3
 * @link      https://github.com/OpenSID/OpenSID
 *
 */

use App\Traits\Migrator;
use App\Enums\StatusEnum;
use Database\Seeders\KeuanganTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    use Migrator;

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('anjungan') && Schema::hasColumn('anjungan', 'tipe')) {
            DB::statement('ALTER TABLE anjungan MODIFY tipe TEXT NULL');
        }

        // tambahkan kolom publikasi di tabel program
        if (Schema::hasTable('program') && ! Schema::hasColumn('program', 'publikasi')) {
            Schema::table('program', function ($table) {
                $table->integer('publikasi')->default(StatusEnum::TIDAK)->after('edate');
            });

            // update data publikasi di tabel program untuk pertama kali
            DB::table('program')->update(['publikasi' => StatusEnum::YA]);
        }

        $this->perbaikiTemplateKeuangan();

        cache()->forget('identitas_desa');
    }

    /**
     * Instalasi baru 2701 beta menyimpan UUID acak sebagai kode template keuangan.
     * Kode asli tidak pernah sepanjang 36 karakter, jadi baris itu aman diganti.
     */
    protected function perbaikiTemplateKeuangan(): void
    {
        if (! Schema::hasTable('keuangan_template')) {
            return;
        }

        $rusak = DB::table('keuangan_template')->whereRaw('length(uuid) = 36');

        if ((clone $rusak)->doesntExist()) {
            return;
        }

        DB::transaction(static function () use ($rusak): void {
            $tahunDesa = DB::table('keuangan')
                ->whereRaw('length(template_uuid) = 36')
                ->distinct()
                ->get(['config_id', 'tahun']);

            // Baris keuangan yang menunjuk kode rusak ikut terhapus lewat foreign key.
            DB::table('keuangan')->whereRaw('length(template_uuid) = 36')->delete();
            $rusak->delete();

            (new KeuanganTemplateSeeder())->run();

            $kode = DB::table('keuangan_template')->pluck('uuid');

            foreach ($tahunDesa as $desa) {
                $sudahAda = DB::table('keuangan')
                    ->where('config_id', $desa->config_id)
                    ->where('tahun', $desa->tahun)
                    ->pluck('template_uuid');

                DB::table('keuangan')->insert($kode->diff($sudahAda)->map(static fn ($uuid): array => [
                    'config_id'     => $desa->config_id,
                    'template_uuid' => $uuid,
                    'tahun'         => $desa->tahun,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ])->values()->all());
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {

    }
};
