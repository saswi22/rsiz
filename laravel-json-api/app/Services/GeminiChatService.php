<?php

namespace App\Services;

use App\Models\Facility;
use App\Models\Schedule;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GeminiChatService
{
    public function shouldRefuseForPrivacy(string $message): bool
    {
        $patterns = [
            '/\bnik\b/i',
            '/\b(no\.?\s*)?rm\b/i',
            '/rekam\s*medis/i',
            '/bpjs/i',
            '/alamat/i',
            '/tanggal\s*lahir/i',
            '/no\.?\s*telepon/i',
            '/nomor\s*telepon/i',
            '/hasil\s*(lab|laboratorium)/i',
            '/riwayat\s*(penyakit|medis)/i',
            '/data\s*pasien/i',
            '/nama\s*pasien/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message)) {
                return true;
            }
        }

        return false;
    }

    public function refusalMessage(): string
    {
        return 'Maaf, saya tidak dapat membantu permintaan yang berkaitan dengan data pribadi pasien. Silakan hubungi admin/CS rumah sakit untuk bantuan lebih lanjut.';
    }

    public function generateReply(string $userMessage): string
    {
        $apiKey = (string) config('services.gemini.api_key');
        $model = (string) config('services.gemini.model', 'gemini-1.5-flash');

        if ($apiKey === '') {
            return 'Maaf, layanan AI sedang belum tersedia. Silakan tunggu balasan admin.';
        }

        $context = $this->buildPublicContext();

        $prompt = implode("\n\n", [
            'Anda adalah asisten virtual Rumah Sakit. Jawab dalam bahasa Indonesia yang sopan, ringkas, dan jelas.',
            'Fokus menjawab pertanyaan seputar jadwal dokter, layanan, dan fasilitas rumah sakit berdasarkan konteks di bawah.',
            'Jika pertanyaan mengarah pada data pribadi pasien atau informasi sensitif, tolak dengan sopan dan arahkan untuk menghubungi admin/CS.',
            'Jangan memberikan diagnosis medis. Jika pasien bertanya tentang kondisi/obat, arahkan untuk konsultasi dokter atau datang ke RS.',
            'KONTEKS PUBLIK RS:',
            $context,
            'PERTANYAAN PASIEN:',
            $userMessage,
        ]);

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

        $response = Http::timeout(15)
            ->retry(1, 200)
            ->post($url, [
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => 512,
                ],
            ]);

        if (!$response->ok()) {
            return 'Maaf, AI sedang mengalami kendala. Silakan tunggu balasan admin.';
        }

        $data = $response->json();
        $text = data_get($data, 'candidates.0.content.parts.0.text');

        if (!is_string($text) || trim($text) === '') {
            return 'Maaf, saya belum bisa menjawab saat ini. Silakan tunggu balasan admin.';
        }

        return trim($text);
    }

    private function buildPublicContext(): string
    {
        $schedules = Schedule::query()
            ->where('is_active', true)
            ->with(['doctor:id,name,specialization'])
            ->limit(40)
            ->get()
            ->map(function (Schedule $s) {
                $doctorName = $s->doctor?->name ?? '-';
                $spec = $s->doctor?->specialization ?? '-';
                $day = $s->day;
                $start = $s->start_time;
                $end = $s->end_time;
                $loc = $s->location ?: '-';

                return "{$doctorName} ({$spec}) - {$day} {$start}-{$end} (Lokasi: {$loc})";
            })
            ->values()
            ->all();

        $services = Service::query()
            ->where('is_active', true)
            ->select(['name', 'description', 'details'])
            ->limit(30)
            ->get()
            ->map(function (Service $s) {
                $desc = trim((string) $s->description);
                $details = trim((string) $s->details);
                $text = $desc !== '' ? $desc : $details;
                $text = Str::limit(preg_replace('/\s+/', ' ', $text), 160);

                return $text !== '' ? "{$s->name}: {$text}" : $s->name;
            })
            ->values()
            ->all();

        $facilities = Facility::query()
            ->select(['name', 'class', 'capacity', 'description', 'facilities'])
            ->limit(30)
            ->get()
            ->map(function (Facility $f) {
                $desc = trim((string) $f->description);
                $fac = trim((string) $f->facilities);
                $text = $desc !== '' ? $desc : $fac;
                $text = Str::limit(preg_replace('/\s+/', ' ', $text), 160);

                $meta = [];
                if (!empty($f->class)) {
                    $meta[] = $f->class;
                }
                if (!empty($f->capacity)) {
                    $meta[] = 'Kapasitas ' . $f->capacity;
                }

                $metaText = count($meta) > 0 ? ' (' . implode(', ', $meta) . ')' : '';

                return $text !== '' ? "{$f->name}{$metaText}: {$text}" : "{$f->name}{$metaText}";
            })
            ->values()
            ->all();

        return implode("\n", array_filter([
            'Jadwal Dokter:',
            ...array_map(fn ($x) => "- {$x}", $schedules),
            '',
            'Layanan:',
            ...array_map(fn ($x) => "- {$x}", $services),
            '',
            'Fasilitas:',
            ...array_map(fn ($x) => "- {$x}", $facilities),
        ]));
    }
}
