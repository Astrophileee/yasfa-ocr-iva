<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use App\Models\Permohonan;


class OcrController extends Controller
{
    // =========================================================================
    // PATH KONFIGURASI — sesuaikan jika Ghostscript / Tesseract di lokasi lain
    // =========================================================================
    private function gsPath(): string
    {
        $userAppData = getenv('LOCALAPPDATA') ? getenv('LOCALAPPDATA') . '\Programs' : '';

        $paths = [
            $userAppData . '\Ghostscript\bin\gswin64c.exe',
            $userAppData . '\Ghostscript\gswin64c.exe',
            'C:\tools\Ghostscript\bin\gswin64c.exe',
            'C:\tools\Ghostscript\gswin64c.exe',
            'C:\Program Files\gs\gs10.04.0\bin\gswin64c.exe',
            'C:\Program Files\gs\gs10.03.1\bin\gswin64c.exe',
            'C:\Program Files\gs\gs10.02.1\bin\gswin64c.exe',
            'C:\Program Files\gs\gs10.01.2\bin\gswin64c.exe',
            'C:\Program Files\gs\gs10.00.0\bin\gswin64c.exe',
            'C:\Program Files\gs\gs9.56.1\bin\gswin64c.exe',
        ];

        // Coba scan folder gs secara dinamis
        $scanDirs = [
            'C:\Program Files\gs',
            'C:\tools\Ghostscript',
            'C:\tools',
            $userAppData . '\Ghostscript',
            $userAppData,
        ];

        foreach ($scanDirs as $dir) {
            if ($dir && is_dir($dir)) {
                foreach (array_reverse(glob($dir . '\*\bin\gswin64c.exe') ?: []) as $p) {
                    if (file_exists($p)) return $p;
                }
                foreach (array_reverse(glob($dir . '\bin\gswin64c.exe') ?: []) as $p) {
                    if (file_exists($p)) return $p;
                }
                foreach (array_reverse(glob($dir . '\gswin64c.exe') ?: []) as $p) {
                    if (file_exists($p)) return $p;
                }
            }
        }

        foreach ($paths as $p) {
            if ($p && file_exists($p)) return $p;
        }

        return 'gswin64c'; // fallback ke PATH
    }

    private function tesseractPath(): string
    {
        $userAppData = getenv('LOCALAPPDATA') ? getenv('LOCALAPPDATA') . '\Programs' : '';

        $paths = [
            $userAppData . '\Tesseract-OCR\tesseract.exe',
            'C:\tools\Tesseract-OCR\tesseract.exe',
            'C:\Program Files\Tesseract-OCR\tesseract.exe',
            'C:\Program Files (x86)\Tesseract-OCR\tesseract.exe',
        ];
        foreach ($paths as $p) {
            if ($p && file_exists($p)) return $p;
        }
        return 'tesseract'; // fallback ke PATH
    }

    // =========================================================================
    // 1. HITUNG HALAMAN PDF (menggunakan Ghostscript — lebih akurat dari regex)
    // =========================================================================
    public function countPages(Request $request)
    {
        try {
            $filePath = storage_path('app/public/' . str_replace('public/', '', $request->file_path));

            if (!File::exists($filePath)) {
                return response()->json(['status' => 'error', 'message' => 'File PDF tidak ditemukan di: ' . $filePath], 404);
            }

            $totalPages = $this->getPdfPageCount($filePath);

            return response()->json([
                'status'      => 'success',
                'total_pages' => $totalPages,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Hitung halaman PDF menggunakan Ghostscript (akurat untuk semua jenis PDF).
     * Fallback ke regex binary jika Ghostscript tidak tersedia.
     */
    private function getPdfPageCount(string $filePath): int
    {
        $gs = $this->gsPath();
        $escapedPath = escapeshellarg($filePath);

        // Metode Ghostscript — paling akurat
        $gsCountCmd = "\"{$gs}\" -q -dNODISPLAY --permit-file-read=\"{$filePath}\" -c \"({$filePath}) (r) file runpdfbegin pdfpagecount = quit\" 2>&1";
        $output = shell_exec($gsCountCmd);
        if ($output && is_numeric(trim($output))) {
            return max(1, (int) trim($output));
        }

        // Alternatif Ghostscript dengan pdfinfo
        $pagesCmd = "\"{$gs}\" -q -dBATCH -dNOPAUSE -dNODISPLAY -sFileName={$escapedPath} -c \"/pdffile (\" FileName (\") (r) file def pdffile runpdfbegin pdfpagecount =\" 2>&1";
        $output2 = shell_exec($pagesCmd);
        if ($output2 && is_numeric(trim($output2))) {
            return max(1, (int) trim($output2));
        }

        // Fallback regex (tidak akurat untuk PDF modern tapi tetap berguna)
        $pdfContent = file_get_contents($filePath);
        $count = preg_match_all('/\/Type\s*\/Page[^s]/i', $pdfContent, $dummy);
        return $count > 0 ? $count : 1;
    }

    // =========================================================================
    // 2. PROSES OCR SATU HALAMAN
    // =========================================================================
    public function processSinglePage(Request $request)
    {
        ini_set('memory_limit', '-1');
        set_time_limit(180);

        $tempFiles = [];
        try {
            $filePath    = storage_path('app/public/' . str_replace('public/', '', $request->file_path));
            $pageNumber  = (int) $request->page_number;
            $gs          = $this->gsPath();
            $tess        = $this->tesseractPath();

            // Pre-check ketersediaan Ghostscript & Tesseract
            if (!$this->isExecutableAvailable($gs)) {
                throw new \Exception("Ghostscript (gswin64c) belum terinstall atau tidak ditemukan di PATH. Silakan install gs_setup.exe di folder %TEMP%\\ocr_installers yang telah dibuka.");
            }
            if (!$this->isExecutableAvailable($tess)) {
                throw new \Exception("Tesseract OCR (tesseract) belum terinstall atau tidak ditemukan di PATH. Silakan install tess_setup.exe di folder %TEMP%\\ocr_installers yang telah dibuka.");
            }

            $tempDir = storage_path('app/public/temp_ocr');
            if (!File::exists($tempDir)) File::makeDirectory($tempDir, 0755, true);

            $baseImage = $tempDir . '/page_' . $pageNumber . '_' . time() . '_' . rand(1000, 9999);

            // ------------------------------------------------------------------
            // A. RASTERISASI: PDF → JPEG (250 DPI - optimal untuk OCR & hemat RAM)
            // ------------------------------------------------------------------
            $jpgPath   = $baseImage . '.jpg';
            $tempFiles[] = $jpgPath;

            $gsCommand = "\"{$gs}\" -dNOPAUSE -dBATCH -sDEVICE=jpeg -r250 -dJPEGQ=95 "
                . "-dFirstPage={$pageNumber} -dLastPage={$pageNumber} "
                . "-sOutputFile=\"{$jpgPath}\" \"{$filePath}\" 2>&1";
            exec($gsCommand, $gsOutput, $gsReturnVar);

            if (!File::exists($jpgPath)) {
                $gsLog = implode("\n", $gsOutput);
                throw new \Exception("Ghostscript gagal rasterisasi. Log: " . $gsLog);
            }

            // ------------------------------------------------------------------
            // B. PREPROCESSING GAMBAR (cepat & hemat memori)
            // ------------------------------------------------------------------
            $imgOriginal = @imagecreatefromjpeg($jpgPath);
            if (!$imgOriginal) throw new \Exception("Gagal memuat gambar dari Ghostscript.");

            // 1. Grayscale & Contrast
            imagefilter($imgOriginal, IMG_FILTER_GRAYSCALE);
            imagefilter($imgOriginal, IMG_FILTER_CONTRAST, -15);

            // Simpan versi "normal"
            $normalPath = $baseImage . '_normal.jpg';
            $tempFiles[] = $normalPath;
            imagejpeg($imgOriginal, $normalPath, 92);

            // Versi "bright" — untuk dokumen pudar
            imagefilter($imgOriginal, IMG_FILTER_BRIGHTNESS, 20);
            $brightPath = $baseImage . '_bright.jpg';
            $tempFiles[] = $brightPath;
            imagejpeg($imgOriginal, $brightPath, 92);

            imagedestroy($imgOriginal);
            gc_collect_cycles();

            // ------------------------------------------------------------------
            // C. OCR dengan Tesseract (LSTM mode — jauh lebih akurat)
            // ------------------------------------------------------------------
            $tessExe = $this->tesseractPath();
            $tessdataDir = storage_path('app/tessdata');

            if (File::exists($tessdataDir . '/ind.traineddata')) {
                putenv('TESSDATA_PREFIX=' . $tessdataDir);
                $_ENV['TESSDATA_PREFIX'] = $tessdataDir;
            }

            // OCR Normal: PSM 3 = Fully automatic page segmentation
            // Gunakan exec() langsung agar path dengan spasi ter-quote dengan benar di Windows
            $outNormal = $baseImage . '_normal_out';
            $tempFiles[] = $outNormal . '.txt';
            $tessEnv = File::exists($tessdataDir . '/ind.traineddata')
                ? 'set "TESSDATA_PREFIX=' . $tessdataDir . '" && '
                : '';
            $tessNormalCmd = $tessEnv . '"' . $tessExe . '" '
                . '"' . $normalPath . '" '
                . '"' . $outNormal . '" '
                . '-l ind+eng --oem 1 --psm 3 --dpi 300 2>&1';
            exec($tessNormalCmd, $outNormalLines, $retNormal);
            $textNormal = File::exists($outNormal . '.txt') ? File::get($outNormal . '.txt') : '';

            // OCR Bright: PSM 6 = Uniform block of text (baik untuk layout KTP)
            $outBright = $baseImage . '_bright_out';
            $tempFiles[] = $outBright . '.txt';
            $tessBrightCmd = $tessEnv . '"' . $tessExe . '" '
                . '"' . $brightPath . '" '
                . '"' . $outBright . '" '
                . '-l ind+eng --oem 1 --psm 6 --dpi 300 2>&1';
            exec($tessBrightCmd, $outBrightLines, $retBright);
            $textBright = File::exists($outBright . '.txt') ? File::get($outBright . '.txt') : '';

            // Gunakan teks yang lebih panjang/kaya sebagai teks utama
            $textPrimary   = strlen($textNormal) >= strlen($textBright) ? $textNormal : $textBright;
            $textSecondary = strlen($textNormal) >= strlen($textBright) ? $textBright : $textNormal;

            // ------------------------------------------------------------------
            // D. SEGMENTASI & DETEKSI DOKUMEN BERDASARKAN POSISI
            // ------------------------------------------------------------------
            $tempExtracted = [];

            // A. DETEKSI KTP
            // Prioritaskan textNormal (PSM 3) karena lebih andal untuk halaman campuran.
            // Ambil teks SEBELUM "KARTU KELUARGA" sebagai segmen KTP.
            $ktpSegment = '';
            $kkNormalOffset = preg_match('/KARTU\s*KELUARGA/i', $textNormal, $kk_n_m, PREG_OFFSET_CAPTURE)
                ? $kk_n_m[0][1] : strlen($textNormal);
            $ktpFromNormal = substr($textNormal, 0, $kkNormalOffset);

            $kkBrightOffset = preg_match('/KARTU\s*KELUARGA/i', $textBright, $kk_b_m, PREG_OFFSET_CAPTURE)
                ? $kk_b_m[0][1] : strlen($textBright);
            $ktpFromBright = substr($textBright, 0, $kkBrightOffset);

            // Pilih segmen terbaik: textNormal lebih diutamakan karena PSM 3 lebih akurat
            if (preg_match('/PROVINSI|NIK|PENDUDUK|KARTU\s*TANDA/i', $ktpFromNormal)) {
                $ktpSegment = $ktpFromNormal;
            } elseif (preg_match('/PROVINSI|NIK|PENDUDUK|KARTU\s*TANDA/i', $ktpFromBright)) {
                $ktpSegment = $ktpFromBright;
            } elseif (!empty(trim($ktpFromNormal))) {
                $ktpSegment = $ktpFromNormal; // coba tetap, mungkin OCR baca label berbeda
            } elseif (!empty(trim($ktpFromBright))) {
                $ktpSegment = $ktpFromBright;
            } else {
                $ktpSegment = $textBright; // tidak ada KK di halaman ini
            }
            if (!empty($ktpSegment) && preg_match('/PROVINSI|NIK|PENDUDUK|KARTU\s*TANDA/i', $ktpSegment)) {
                $dataKtp = $this->extractDataFromText($ktpSegment, 'KTP');
                if (!empty($dataKtp['KTP']['NIK']) || !empty($dataKtp['KTP']['Nama Lengkap'])) {
                    preg_match('/PROVINSI|NIK/i', $textBright, $m, PREG_OFFSET_CAPTURE);
                    $pos = isset($m[0][1]) ? $m[0][1] : 1001;
                    while (isset($tempExtracted[$pos])) $pos++;
                    $tempExtracted[$pos] = $dataKtp;
                }
            }

            // B. DETEKSI KK
            $kkSegment = $textNormal;
            if (preg_match('/KARTU\s*KELUARGA/i', $kkSegment, $m, PREG_OFFSET_CAPTURE)) {
                $kkSegment = substr($kkSegment, $m[0][1]);
                if (preg_match('/PROVINSI\s*JAWA/i', $kkSegment, $m2, PREG_OFFSET_CAPTURE)) {
                    if ($m2[0][1] > 50) {
                        $kkSegment = substr($kkSegment, 0, $m2[0][1]);
                    }
                }
            }
            if (preg_match('/KARTU\s*KELUARGA|Kepala\s*Keluarga/i', $kkSegment)) {
                $dataKk = $this->extractDataFromText($kkSegment, 'KK');
                if (!empty($dataKk['Kartu Keluarga']['No KK']) || !empty($dataKk['Kartu Keluarga']['Kepala Keluarga'])) {
                    preg_match('/KARTU\s*KELUARGA/i', $textNormal, $m, PREG_OFFSET_CAPTURE);
                    $pos = isset($m[0][1]) ? $m[0][1] : 2002;
                    while (isset($tempExtracted[$pos])) $pos++;
                    $tempExtracted[$pos] = $dataKk;
                }
            }

            // C. DETEKSI DOKUMEN LAINNYA
            $docTypes = [
                'NPWP'        => ['Pola' => 'NPWP|DIREKTORAT JENDERAL PAJAK',          'Key' => 'NPWP'],
                'SERTIFIKAT'  => ['Pola' => 'SERTIPIKAT|BADAN PERTANAHAN|HAK MILIK',   'Key' => 'Sertifikat Tanah'],
                'SPPT'        => ['Pola' => 'SURAT PEMBERITAHUAN PAJAK|SPPT|NOP',       'Key' => 'SPPT PBB'],
                'WARIS'       => ['Pola' => 'KETERANGAN WARIS|AHLI WARIS',              'Key' => 'Surat Keterangan Waris'],
                'NIKAH'       => ['Pola' => 'AKTA NIKAH|BUKU NIKAH',                   'Key' => 'Akta Nikah'],
                'KELAHIRAN'   => ['Pola' => 'AKTA KELAHIRAN|KUTIPAN AKTA KELAHIRAN',   'Key' => 'Akta Kelahiran'],
                'KEMATIAN'    => ['Pola' => 'AKTA KEMATIAN|SURAT KETERANGAN KEMATIAN', 'Key' => 'Akta Kematian'],
                'PAJAK_DAERAH'=> ['Pola' => 'BPHTB|SSP|SURAT SETORAN PAJAK',           'Key' => 'Bukti Bayar Pajak'],
            ];

            $fallbackPos = 3000;
            foreach ($docTypes as $type => $config) {
                $data = $this->extractDataFromText($textPrimary, $type);
                $docData = $data[$config['Key']] ?? [];
                // Pastikan minimal ada satu field yang terisi (bukan hanya array kosong)
                $hasContent = !empty($docData) &&
                    !empty(array_filter(array_values($docData), fn($v) => !empty(trim((string)$v))));
                if ($hasContent) {
                    preg_match('/' . $config['Pola'] . '/i', $textPrimary, $m, PREG_OFFSET_CAPTURE);
                    $pos = isset($m[0][1]) ? $m[0][1] : $fallbackPos;
                    while (isset($tempExtracted[$pos])) $pos++;
                    $tempExtracted[$pos] = $data;
                    $fallbackPos += 10;
                }
            }

            ksort($tempExtracted);
            $extractedData = [];
            foreach ($tempExtracted as $data) {
                $extractedData = array_merge($extractedData, $data);
            }

            // Bersihkan file sementara
            foreach ($tempFiles as $tmp) {
                if (File::exists($tmp)) File::delete($tmp);
            }

            return response()->json([
                'status' => 'success',
                'page'   => $pageNumber,
                'data'   => $extractedData,
            ]);

        } catch (\Throwable $e) {
            foreach ($tempFiles as $tmp) {
                if (File::exists($tmp)) File::delete($tmp);
            }
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Helper: muat gambar dari path, mendukung PNG dan JPEG
     */
    private function loadImage(string $path)
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'png') return @imagecreatefrompng($path);
        return @imagecreatefromjpeg($path);
    }

    // =========================================================================
    // 3. SIMPAN DATA TERVERIFIKASI KE DATABASE
    // =========================================================================
    public function saveVerifiedData(Request $request)
    {
        $request->validate([
            'permohonan_id' => 'required|integer|exists:permohonans,id',
            'ocr_data'      => 'required|array',
        ]);

        try {
            $permohonan = Permohonan::findOrFail($request->permohonan_id);
            $permohonan->update([
                'ocr_result' => $request->ocr_data,
                'ocr_status' => 'terverifikasi',
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Data OCR berhasil disimpan dan terverifikasi.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal menyimpan data: ' . $e->getMessage(),
            ], 500);
        }
    }

    // =========================================================================
    // 4. EKSTRAKSI DATA DARI TEKS OCR
    // =========================================================================
    private function extractDataFromText($text, $docType): array
    {
        $results = [];
        $lines   = explode("\n", $text);

        // ---------------------------------------------------------------
        // KTP
        // ---------------------------------------------------------------
        if ($docType === 'KTP') {
            // NIK — hanya proses angka-only fix untuk field ini
            $ktpNik = '';
            // Coba cari label NIK terlebih dahulu
            if (preg_match('/(?:NIK|N1K|N\.I\.K)\s*[:\|\.]*\s*([\d\s\-Oo0IlL]{14,22})/i', $text, $m)) {
                $ktpNik = substr($this->fixOcrDigitsOnly($m[1]), 0, 16);
            }
            // Fallback: cari baris yang mengandung 16 digit (dengan toleransi spasi)
            if (strlen($ktpNik) < 16) {
                foreach ($lines as $line) {
                    if (preg_match('/PROVINSI|KABUPATEN|KOTA|KARTU|PENDUDUK|TANDA/i', $line)) continue;
                    $lineFixed = $this->fixOcrDigitsOnly($line);
                    // Toleransi: angka mungkin dipisah spasi oleh OCR
                    $digitsOnly = preg_replace('/[^0-9]/', '', $lineFixed);
                    if (strlen($digitsOnly) >= 16 && strlen($digitsOnly) <= 19) {
                        $ktpNik = substr($digitsOnly, 0, 16);
                        break;
                    }
                }
            }

            // Nama — regex diperluas untuk nama dengan bin/binti/tanda hubung
            $nama = $this->matchLineBetween($text, ['Nama', 'Narna', 'Noma', 'Name'], ['Tempat', 'Lahir', 'Tgl', 'Ternpat', 'Jenis', 'Kelamin']);
            if (!$nama) {
                $nama = $this->matchRegex('/(?:Nama|Narna|Name)\s*[:\;\|\.]?\s*([A-Za-z][A-Za-z\s\.\,\'\-\/]+)/i', $text);
            }
            // Bersihkan sisa yang tercampur dari field lain
            $nama = trim(preg_replace('/(Tempat|Lahir|Jenis|Kelamin|Gol|Tgl|Pekerjaan).*$/si', '', $nama));
            $nama = preg_replace('/\s+/', ' ', $nama);
            // Hapus karakter non-nama di awal
            $nama = ltrim($nama, ':;|. ');

            // Tempat/Tgl Lahir
            $ttl = $this->matchLineBetween($text, ['Lahir', 'Tgl\.\s*Lahir', 'Tempat', 'Ternpat'], ['Jenis', 'Kelamin', 'Keiamin', 'Gol', 'Darah', 'Alamat']);
            if (!$ttl || !preg_match('/\d/', $ttl)) {
                // Coba cari format: Nama Kota, DD-MM-YYYY
                if (preg_match('/([A-Za-z\s]+)[,\/\|]?\s*(\d{1,2}[\-\.\/]\d{1,2}[\-\.\/]\d{4})/i', $text, $m)) {
                    $kota = trim(preg_replace('/.*(?:Tempat|Lahir|Tgl)[^\w]*/i', '', $m[1]));
                    $ttl  = trim($kota) . ', ' . str_replace(['.', '/'], '-', $m[2]);
                }
            }
            $ttl = preg_replace('/\s+/', ' ', trim($ttl));

            // Jenis Kelamin
            $jk = '';
            if (preg_match('/(LAKI[\s\-]*LAKI|PEREMPUAN)/i', $text, $m)) {
                $raw = strtoupper(str_replace(' ', '', $m[1]));
                $jk  = ($raw === 'LAKILAKI') ? 'LAKI-LAKI' : 'PEREMPUAN';
            }

            // Alamat — bisa multi-baris, dibatasi maksimal 2 baris
            $alamat = $this->matchLineBetween($text, ['Alamat', 'Aiamat', 'Alarnat'], ['RT', 'RW', 'Kel\.', 'Kelurahan', 'Desa', 'Kecamatan', 'Kec\.']);
            if (!$alamat) {
                $alamat = $this->matchRegex('/(?:Alamat|Aiamat|Alarnat)\s*[:\;\|\.]?\s*([A-Za-z0-9][A-Za-z0-9\s\.\,\'\-\/]+)/i', $text);
            }
            // Tambahkan RT/RW jika ada
            $rtRw = '';
            if (preg_match('/RT\s*[\/\.]?\s*(\d{1,4})\s*[\/\.]?\s*RW\s*[\/\.]?\s*(\d{1,4})/i', $text, $m)) {
                $rtRw = ' RT ' . $m[1] . '/RW ' . $m[2];
            }

            // Agama
            $agama = '';
            if (preg_match('/(ISLAM|KRISTEN|KATHOLIK|KATOLIK|HINDU|BUDDHA|KONGHUCU)/i', $text, $m)) {
                $agama = strtoupper($m[1]);
                if ($agama === 'KATOLIK') $agama = 'KATHOLIK';
            }

            // Pekerjaan
            $pekerjaan = $this->matchLineBetween($text, ['Pekerjaan', 'Pekerja', 'Pekerjaon', 'Pekeriaan'], ['Kewarganegaraan', 'WNI', 'WNA', 'Berlaku', 'Masa']);
            if (!$pekerjaan) {
                $pekerjaan = $this->matchRegex('/(?:Pekerjaan|Pekerja)\s*[:\;\|\.]?\s*([A-Za-z0-9][A-Za-z0-9\s\.\,\'\/\-]+)/i', $text);
            }
            $pekerjaan = trim(preg_replace('/(Kewarganegaraan|WNI|WNA|Berlaku).*$/si', '', $pekerjaan));

            $results['KTP'] = [
                'NIK'              => $ktpNik,
                'Nama Lengkap'     => $nama,
                'Tempat/Tgl Lahir' => $ttl,
                'Jenis Kelamin'    => $jk,
                'Alamat'           => trim($alamat . $rtRw),
                'Agama'            => $agama,
                'Pekerjaan'        => $pekerjaan,
            ];
        }

        // ---------------------------------------------------------------
        // KK — Kartu Keluarga
        // ---------------------------------------------------------------
        if ($docType === 'KK') {
            if (preg_match('/KARTU\s*KELUARGA|Nama\s*Kepala/i', $text)) {
                $noKk = '';

                // Batasi pencarian No KK ke area HEADER KK saja (sebelum tabel anggota)
                // Ini mencegah pencocokan salah pada kolom tabel "No. Paspor", "No. KITAP", NIP dsb.
                $kkHeaderText = '';
                if (preg_match('/KARTU\s*KELUARGA([\s\S]{0,350})/i', $text, $hm)) {
                    $kkHeaderText = $hm[1];
                    // Potong sebelum tabel anggota dimulai
                    foreach (['Nama\s+Lengkap', 'No\.\s+Nama', 'Kelamin\s+Tempat', 'NIK\s+Jenis'] as $stopPat) {
                        if (preg_match('/' . $stopPat . '/i', $kkHeaderText, $stop_m, PREG_OFFSET_CAPTURE)) {
                            $kkHeaderText = substr($kkHeaderText, 0, $stop_m[0][1]);
                            break;
                        }
                    }
                }

                // Cari "No." diikuti angka dalam area header (digit mungkin terpisah spasi)
                if (!empty($kkHeaderText) && preg_match('/No\.?\s*([\dOoIlL\s]{14,25})/i', $kkHeaderText, $m)) {
                    $raw  = $this->fixOcrDigitsOnly($m[1]);
                    $digs = preg_replace('/[^0-9]/', '', $raw);
                    // Hapus leading zero berlebih (artefak OCR)
                    while (strlen($digs) > 16 && $digs[0] === '0') {
                        $digs = substr($digs, 1);
                    }
                    if (strlen($digs) >= 14) {
                        $noKk = substr($digs, 0, 16);
                    }
                }

                // Fallback: cari baris 16 digit non-zero SEBELUM tabel anggota
                if (strlen($noKk) < 14) {
                    $inMemberTable = false;
                    foreach ($lines as $line) {
                        if (preg_match('/Nama\s+Lengkap|No\.\s*Nama/i', $line)) { $inMemberTable = true; }
                        if ($inMemberTable) continue;
                        if (preg_match('/NIP|Tangan|Cap|Paspor|KITAP|KARTU|KELUARGA|KEPALA|DINAS/i', $line)) continue;
                        $lineFixed = $this->fixOcrDigitsOnly($line);
                        $digs      = preg_replace('/[^0-9]/', '', $lineFixed);
                        if (strlen($digs) >= 16 && strlen($digs) <= 18 && $digs[0] !== '0') {
                            $noKk = substr($digs, 0, 16);
                            break;
                        }
                    }
                }

                $kepalaKeluarga = $this->matchLineBetween($text, ['Kepala\s*Keluarga', 'Nama\s*Kepala'], ['Alamat', 'RT', 'RW', 'Desa', 'Kelurahan', 'Kecamatan']);
                // Hapus sisa kata "Keluarga" di awal (dari label "Nama Kepala Keluarga")
                $kepalaKeluarga = preg_replace('/^Keluarga\s+/i', '', $kepalaKeluarga);
                // Potong jika ada kata Desa/Kelurahan/Kecamatan yang ikut tertangkap
                $kepalaKeluarga = preg_replace('/\s*(Desa|Kelurahan|DesaKelurahan|Kecamatan|Kec\.?|RT\/|Alamat).*/si', '', $kepalaKeluarga);
                // Bersihkan noise karakter non-nama
                $kepalaKeluarga = preg_replace('/[^A-Za-z\s\.\'\-]/', '', $kepalaKeluarga);
                $kepalaKeluarga = preg_replace('/\s+/', ' ', trim($kepalaKeluarga));

                $kkData = [
                    'No KK'          => $noKk,
                    'Kepala Keluarga'=> $kepalaKeluarga,
                ];

                // Ekstraksi anggota keluarga berdasarkan NIK 16 digit
                $anggotaCount  = 1;
                $extractedNiks = [];

                foreach ($lines as $line) {
                    if (preg_match('/NIP|Tangan|Cap|Kades|Lurah|Camat|Nomor\s*KK/i', $line)) continue;

                    $lineFixed = $this->fixOcrDigitsOnly($line);
                    // Cari 16 digit yang berdiri sendiri (tidak bagian dari angka lebih panjang)
                    if (preg_match('/(?<!\d)(\d{16})(?!\d)/', $lineFixed, $match)) {
                        $nik = $match[1];
                        if ($nik === $noKk || in_array($nik, $extractedNiks)) continue;

                        $extractedNiks[] = $nik;

                        // Nama sebelum NIK di baris yang sama
                        $pos          = strpos($lineFixed, $nik);
                        $beforeNik    = substr($line, 0, $pos);
                        $name         = preg_replace('/^[\d\W_]+/', '', $beforeNik);
                        $name         = trim(preg_replace('/[^A-Za-z\s\.\'\-]/', '', $name));
                        $name         = preg_replace('/\s+/', ' ', $name);
                        // Hapus awalan karakter angka yang terdeteksi salah sebagai huruf
                        $name         = preg_replace('/^[IlJj1]\s+/', '', $name);

                        if (empty($name) || strlen($name) < 2) $name = '(Nama tidak terbaca)';

                        $kkData['Anggota ' . $anggotaCount] = $name . ' — ' . $nik;
                        $anggotaCount++;
                    }
                }

                $results['Kartu Keluarga'] = $kkData;
            }
        }

        // ---------------------------------------------------------------
        // NPWP
        // ---------------------------------------------------------------
        if ($docType === 'NPWP') {
            if (preg_match('/NPWP|DIREKTORAT\s*JENDERAL\s*PAJAK|KPP/i', $text)) {
                // Format NPWP: XX.XXX.XXX.X-XXX.XXX (15 digit)
                $noNpwp = $this->matchRegex('/(\d{2}[\.\s]?\d{3}[\.\s]?\d{3}[\.\s]?\d{1}[\-\s]?\d{3}[\.\s]?\d{3})/i', $text);
                if (!$noNpwp) {
                    $noNpwp = $this->matchRegex('/NPWP\s*[:\.\|]?\s*([\d\.\-\s]+)/i', $text);
                }

                $results['NPWP'] = [
                    'No NPWP'       => preg_replace('/\s+/', '', $noNpwp), // hapus spasi dalam nomor
                    'Nama Terdaftar'=> $this->matchLineBetween($text, ['Nama'], ['Alamat', 'NPWP', 'KPP', 'Jenis']),
                ];
            }
        }

        // ---------------------------------------------------------------
        // SERTIFIKAT TANAH
        // ---------------------------------------------------------------
        if ($docType === 'SERTIFIKAT') {
            if (preg_match('/SERTIPIKAT|SERTIFIKAT|BADAN\s*PERTANAHAN|HAK\s*MILIK|HAK\s*GUNA/i', $text)) {
                $jenisHak = '';
                if (preg_match('/(HAK\s*MILIK|HAK\s*GUNA\s*BANGUNAN|HAK\s*GUNA\s*USAHA|HAK\s*PAKAI)/i', $text, $m)) {
                    $jenisHak = strtoupper(preg_replace('/\s+/', ' ', $m[1]));
                }

                $nomorSertifikat = $this->matchRegex('/(?:No\.?\s*|Nomor\s*)[:\.]?\s*(\d[\d\.\/\-]+)/i', $text);
                $nib             = $this->matchRegex('/NIB\s*[:\.]?\s*([\d\.\-\/]+)/i', $text);
                $kabKota         = $this->matchRegex('/(?:Kabupaten|Kota)\s*[:\.]?\s*([A-Za-z\s]+?)(?:\n|Provinsi|$)/i', $text);

                $results['Sertifikat Tanah'] = [
                    'Jenis Hak'             => $jenisHak,
                    'Nomor Sertifikat'      => $nomorSertifikat,
                    'Nomor Induk Bidang (NIB)' => $nib,
                    'Kabupaten/Kota'        => trim($kabKota),
                ];
            }
        }

        // ---------------------------------------------------------------
        // SPPT PBB
        // ---------------------------------------------------------------
        if ($docType === 'SPPT') {
            if (preg_match('/SURAT\s*PEMBERITAHUAN\s*PAJAK|SPPT|PAJAK\s*BUMI/i', $text)) {
                $nop = $this->matchRegex('/NOP\s*[:\.]?\s*([\d\.\-\s]+)/i', $text);
                $nop = preg_replace('/[^0-9\.\-]/', '', $nop);

                $results['SPPT PBB'] = [
                    'Nomor Objek Pajak (NOP)' => $nop,
                    'Nama Wajib Pajak'        => $this->matchLineBetween($text, ['NAMA\s*WAJIB\s*PAJAK', 'WAJIB\s*PAJAK'], ['LETAK', 'ALAMAT', 'TAHUN', 'KELAS']),
                    'Tahun Pajak'             => $this->matchRegex('/TAHUN\s*[:\.]?\s*(\d{4})/i', $text),
                ];
            }
        }

        // ---------------------------------------------------------------
        // SURAT KETERANGAN WARIS
        // ---------------------------------------------------------------
        if ($docType === 'WARIS') {
            if (preg_match('/KETERANGAN\s*WARIS|AHLI\s*WARIS|HAK\s*MEWARIS/i', $text)) {
                $results['Surat Keterangan Waris'] = [
                    'Nama Pewaris / Almarhum' => $this->matchRegex('/(?:Almarhum|Almarhumah|pewaris|nama)\s*[:\.]?\s*([A-Za-z\s\.\,]+)/i', $text),
                    'Keterangan Tambahan'     => 'Periksa daftar ahli waris secara manual pada dokumen asli.',
                ];
            }
        }

        // ---------------------------------------------------------------
        // AKTA NIKAH
        // ---------------------------------------------------------------
        if ($docType === 'NIKAH') {
            if (preg_match('/AKTA\s*NIKAH|BUKU\s*NIKAH|KEMENTERIAN\s*AGAMA/i', $text)) {
                $results['Akta Nikah'] = [
                    'Nomor Akta' => $this->matchRegex('/Nomor\s*[:\.]?\s*([0-9\/\-]+)/i', $text),
                    'Nama Suami' => $this->matchLineBetween($text, ['Suami', 'Laki-laki', 'Pria'], ['Istri', 'Isteri', 'Wanita', 'Perempuan', 'Tanggal']),
                    'Nama Istri' => $this->matchLineBetween($text, ['Istri', 'Isteri', 'Wanita', 'Perempuan'], ['Wali', 'Saksi', 'Tanggal', 'Tempat']),
                ];
            }
        }

        // ---------------------------------------------------------------
        // AKTA KELAHIRAN
        // ---------------------------------------------------------------
        if ($docType === 'KELAHIRAN') {
            if (preg_match('/AKTA\s*KELAHIRAN|KUTIPAN\s*AKTA\s*KELAHIRAN/i', $text)) {
                $namaAnak = $this->matchRegex('/bahwa\s+di\s+.*?telah\s+lahir\s*:\s*([A-Za-z\s]+)/i', $text);
                if (!$namaAnak) {
                    $namaAnak = $this->matchLineBetween($text, ['Nama'], ['Jenis', 'Kelamin', 'Tempat', 'Lahir', 'Anak']);
                }

                $results['Akta Kelahiran'] = [
                    'Nama Anak'     => $namaAnak,
                    'Nama Ayah'     => $this->matchLineBetween($text, ['Ayah', 'Nama\s*Ayah'], ['Ibu', 'Nama\s*Ibu', 'Pekerjaan', 'Alamat']),
                    'Nama Ibu'      => $this->matchLineBetween($text, ['Ibu', 'Nama\s*Ibu'], ['Pekerjaan', 'Alamat', 'NIK']),
                    'Tanggal Lahir' => $this->matchRegex('/(?:tanggal|tgl|lahir)[^\d]*(\d{1,2}[\s\-\.]\w+[\s\-\.]\d{4})/i', $text),
                ];
            }
        }

        // ---------------------------------------------------------------
        // AKTA KEMATIAN
        // ---------------------------------------------------------------
        if ($docType === 'KEMATIAN') {
            if (preg_match('/AKTA\s*KEMATIAN|SURAT\s*KETERANGAN\s*KEMATIAN/i', $text)) {
                $results['Akta Kematian'] = [
                    'Nama Almarhum'    => $this->matchRegex('/(?:telah\s+meninggal\s+dunia|nama)\s*[:\.]?\s*([A-Za-z\s\.\,]+)/i', $text),
                    'Tanggal Meninggal'=> $this->matchRegex('/tanggal\s+([0-9]{1,2}\s+[A-Za-z]+\s+[0-9]{4})/i', $text),
                ];
            }
        }

        // ---------------------------------------------------------------
        // BPHTB / BUKTI BAYAR PAJAK
        // ---------------------------------------------------------------
        if ($docType === 'PAJAK_DAERAH') {
            if (preg_match('/BPHTB|SSP|SURAT\s*SETORAN\s*PAJAK|PAJAK\s*DAERAH/i', $text)) {
                $jenisP = preg_match('/BPHTB/i', $text) ? 'BPHTB' : 'SSP / Lainnya';
                $nominal = $this->matchRegex('/Rp\.?\s*([0-9\.,]+)/i', $text);

                $results['Bukti Bayar Pajak'] = [
                    'Jenis Pajak'   => $jenisP,
                    'Nama Penyetor' => $this->matchRegex('/Nama\s*Wajib\s*Pajak\s*[:\.]?\s*([A-Za-z\s\.\,]+)/i', $text),
                    'Nominal'       => $nominal ? 'Rp ' . $nominal : '',
                ];
            }
        }

        return $results;
    }

    // =========================================================================
    // FUNGSI PEMBANTU (HELPER)
    // =========================================================================

    /**
     * Koreksi karakter OCR yang salah — HANYA untuk field angka (NIK, No KK, dll).
     * Tidak dipakai pada nama, alamat, atau teks umum.
     */
    private function fixOcrDigitsOnly(string $text): string
    {
        return str_replace(
            ['O', 'o', 'D', 'Q', 'I', 'l', 'i', '|', 'S', 's', 'B', 'G', 'Z', 'z', 'T'],
            ['0', '0', '0', '0', '1', '1', '1', '1', '5', '5', '8', '6', '2', '2', '7'],
            $text
        );
    }

    /**
     * Cari teks yang berada di antara dua label, dibatasi per baris (tidak greedy lintas dokumen).
     * Jauh lebih akurat dari matchBetween() yang lama karena menggunakan [^\n] bukan [\s\S].
     */
    private function matchLineBetween(string $text, array $startWords, array $endWords): string
    {
        $start  = '(?:' . implode('|', $startWords) . ')';
        $end    = '(?:' . implode('|', $endWords) . ')';

        // Coba cari di baris yang sama dulu
        if (preg_match('/' . $start . '\s*[:\;\|\.]?\s*([^\n]{1,80})(?=' . $end . '|\n|$)/ui', $text, $m)) {
            $result = trim($m[1]);
            if (strlen($result) > 1) {
                return preg_replace('/\s+/', ' ', preg_replace('/[^\x20-\x7E\p{L}\p{N}\s\.\,\'\-]/u', '', $result));
            }
        }

        // Coba di baris berikutnya setelah label
        if (preg_match('/' . $start . '\s*[:\;\|\.]?\s*\n\s*([^\n]{1,80})/ui', $text, $m)) {
            $result = trim($m[1]);
            if (strlen($result) > 1) {
                return preg_replace('/\s+/', ' ', preg_replace('/[^\x20-\x7E\p{L}\p{N}\s\.\,\'\-]/u', '', $result));
            }
        }

        return '';
    }

    /**
     * Cari teks dengan regex langsung dan kembalikan grup pertama.
     */
    private function matchRegex(string $pattern, string $text): string
    {
        if (preg_match($pattern, $text, $matches)) {
            return trim(preg_replace('/\s+/', ' ', $matches[1]));
        }
        return '';
    }

    // =========================================================================
    // 5. VIEW PDF (serve file dengan aman)
    // =========================================================================
    private function isExecutableAvailable(string $cmd): bool
    {
        if (file_exists($cmd)) return true;
        $out = @shell_exec("where " . escapeshellarg($cmd) . " 2>&1");
        return !empty($out) && !str_contains(strtolower($out), 'could not find') && !str_contains(strtolower($out), 'error');
    }

    public function viewPdf(Request $request)
    {
        $filePath = $request->query('path');
        $fullPath = storage_path('app/public/' . str_replace('public/', '', $filePath));

        if (!\Illuminate\Support\Facades\File::exists($fullPath)) {
            abort(404, 'File tidak ditemukan di: ' . $fullPath);
        }

        return response()->file($fullPath, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . basename($fullPath) . '"',
        ]);
    }
}