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

use App\Models\PendudukMandiri;
use App\Services\Auth\Traits\LoginRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Anjungan\Models\Anjungan;

class AuthenticatedSessionController extends Web_Controller
{
    use LoginRequest;

    /**
     * Attempt to get the guard.
     */
    protected $guard = 'penduduk';

    public function __construct()
    {
        parent::__construct();

        if (setting('layanan_mandiri') == 0) {
            show_404();
        }
    }

    /**
     * Display the login view.
     */
    public function create()
    {
        $macAddress = $this->input->get('mac_address', true);
        $token      = $this->input->get('token_layanan', true);

        // TODO: apa masih digunakan untuk autentikasi dengan mac address?
        if (($macAddress && $token == setting('layanan_opendesa_token')) || Auth::guard($this->guard)->check()) {
            $this->session->mac_address = $macAddress;

            return redirect('layanan-mandiri/beranda');
        }

        return view('layanan_mandiri.auth.login', [
            'header'              => $this->header,
            'latar_login_mandiri' => (new App\Models\Theme())->latarLoginMandiri(),
            'cek_anjungan'        => $this->cek_anjungan,
            'form_action'         => site_url('layanan-mandiri/cek'),
        ]);
    }

    /**
     * Display the login view.
     */
    public function createEktp()
    {
        $macAddress = $this->input->get('mac_address', true);
        $token      = $this->input->get('token_layanan', true);

        if (($macAddress && $token == setting('layanan_opendesa_token')) || Auth::guard($this->guard)->check()) {
            $this->session->mac_address = $macAddress;

            return redirect('layanan-mandiri/beranda');
        }

        return view('layanan_mandiri.auth.login-ektp', [
            'header'              => $this->header,
            'latar_login_mandiri' => (new App\Models\Theme())->latarLoginMandiri(),
            'cek_anjungan'        => $this->cek_anjungan,
            'form_action'         => site_url('layanan-mandiri/cek-ektp'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store()
    {
        $request = request();

        if ($request->has('nik') || ($request->has('tag_id_card') && $request->has('password'))) {
            
            if ($this->cek_anjungan && $request->has('anjungan_uuid')) {
                $anjungan = Anjungan::where('uuid', $request->anjungan_uuid)->first();
                if (! $anjungan) {
                    redirect_with('error', 'Anjungan tidak ditemukan.', ci_route('layanan-mandiri/masuk'));
                }

                if (! $anjungan->status) {
                    redirect_with('error', 'Anjungan belum diaktifkan oleh admin.', ci_route('layanan-mandiri/masuk'));
                }

                $this->session->set_userdata('anjungan_uuid', $request->anjungan_uuid);
            }

            // Login menggunakan NIK atau E-KTP dan password
            $respons = $this->authenticate([
                'query' => fn ($q) => $q->when(
                    $this->caseQueryExist($request),
                    static fn ($q) => $q->status(0),
                    static fn ($q) => $q->status(1)
                ),
            ]);

            // Rate limit / validasi gagal: hentikan, jangan lanjut seolah login berhasil
            if ($respons !== null) {
                return $respons;
            }

            if (Hash::needsRehash(Auth::guard($this->guard)->user()->getAuthPassword())) {
                Auth::guard($this->guard)->user()->forceFill([
                    'pin' => Hash::make($request->password),
                ])->save();
            }
        } elseif ($request->has('tag_id_card')) {
            // Login menggunakan E-KTP tanpa password
            $respons = $this->authenticateEktp($request);

            // Kartu tidak dikenal / rate limit: hentikan, jangan lanjut seolah login berhasil
            if ($respons !== null) {
                return $respons;
            }
        }

        $this->session->sess_regenerate();

        if ($this->session->is_anjungan) {
            redirect(route('anjungan.beranda.index'));
        }
        redirect(route('layanan-mandiri.beranda.index'));
    }

    public function destroy()
    {
        auth('penduduk')->logout();
        auth('pendudukGuest')->logout();

        $redirect = 'layanan-mandiri/masuk';

        if ($this->session->login_penduduk_guest) {
            $redirect = 'anjungan-mandiri/penduduk-guest';
        }

        $this->session->unset_userdata([
            'mandiri', 'is_login',
            'is_anjungan', 'data_permohonan',
            'auth_mandiri', 'login_ektp',
            'login_penduduk_guest',
            'anjungan_uuid',
        ]);

        return redirect($redirect);
    }

    /**
     * Endpoint untuk memvalidasi anjungan_uuid dari client-side via AJAX.
     * Jika valid, buat session dan kirim response json.
     * (Disalin dari Premium v2603; dipakai halaman login modul Anjungan.)
     */
    public function cekAnjunganAjax()
    {
        // Ambil UUID dari request POST
        $uuid = $this->input->post('anjungan_uuid') ?? null;

        if ($uuid && ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            $uuid = null;
        }

        $is_anjungan = false;
        // Tanpa modul Anjungan (add-on tidak terpasang atau diblokir PemeriksaIonCube) kelasnya tidak ada
        if ($uuid && class_exists(Anjungan::class)) {
            // Cek ke database apakah UUID ini valid dan tipenya adalah ANJUNGAN
            $anjungan = Anjungan::where('uuid', $uuid)
                ->whereJsonContains('tipe', Anjungan::ANJUNGAN)
                ->first();

            if ($anjungan && $anjungan->status) {
                $this->session->set_userdata('anjungan_uuid', $uuid);
                $is_anjungan = true;
            }
        }

        // Matikan view agar tidak ada output HTML, dan kirim header JSON
        $this->output
            ->set_status_header(200)
            ->set_content_type('application/json', 'utf-8')
            ->set_output(json_encode(['is_anjungan' => $is_anjungan]))
            ->_display();

        exit;
    }

    protected function authenticateEktp(Request $request)
    {
        $this->ensureIsNotRateLimited();

        $this->validated($request, $this->rules());

        $user = PendudukMandiri::query()
            ->whereRelation('penduduk', 'tag_id_card', $request->tag_id_card)
            ->when(
                $this->caseQueryExist($request),
                static fn ($q) => $q->status(0),
                static fn ($q) => $q->status(1)
            )
            ->first();

        if (! $user) {
            RateLimiter::hit($this->throttleKey(), config_item('lockout_time'));

            try {
                throw ValidationException::withMessages([
                    'email' => trans('auth.failed'),
                ]);
            } catch (ValidationException $e) {
                return $this->invalid($request, $e);
            }
        }

        Auth::guard($this->guard)->login($user);

        RateLimiter::clear($this->throttleKey());
    }

    protected function rules()
    {
        $request    = request();
        $credential = [];

        if ($request->has('nik')) {
            // Validasi login menggunakan NIK
            $this->session->set_userdata('login_ektp', false);
            $credential = [
                'nik'      => ['required', 'digits:16', 'regex:/^\d{16}$/'],
                'password' => 'required',
            ];
        } elseif ($request->has('tag_id_card') && $request->has('password')) {
            // Validasi login menggunakan E-KTP dan password
            $this->session->set_userdata('login_ektp', true);
            $credential = [
                'tag_id_card' => ['required', 'digits:10', 'regex:/^\d{10}$/'],
                'password'    => 'required',
            ];
        } else {
            // Validasi login menggunakan E-KTP tanpa password
            $this->session->set_userdata('login_ektp', true);
            $credential = [
                'tag_id_card' => ['required', 'digits:10', 'regex:/^\d{10}$/'],
            ];
        }

        return $credential;
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    protected function throttleKey()
    {
        $key = request('nik') ?: request('tag_id_card');

        return Str::transliterate($key . '|' . request()->ip());
    }

    /**
     * Query untuk memeriksa pendaftaran yang belum melakukan verifikasi,
     * pendaftar akan tetap bisa login meskipun belum aktif
     * untuk melakukan verifikasi.
     */
    protected function caseQueryExist(Request $request): bool
    {
        return PendudukMandiri::query()
            ->when(
                $request->nik,
                static fn ($query) => $query->whereRelation('penduduk', 'nik', $request->nik),
                static fn ($query) => $query->whereRelation('penduduk', 'tag_id_card', $request->tag_id_card)
            )
            ->whereNotNull('scan_ktp')
            ->whereNotNull('scan_kk')
            ->whereNotNull('foto_selfie')
            ->whereHas('penduduk', static function ($query) {
                $query->whereNull('email_tgl_verifikasi')
                    ->orWhereNull('telegram_tgl_verifikasi');
            })
            ->exists();
    }
}
