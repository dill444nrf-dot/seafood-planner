<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Models\SeafoodList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class SeafoodApiController extends Controller
{
    // 1. EXTERNAL API: Ambil daftar resep seafood & pastikan 100% Bahasa Indonesia
    public function externalSeafood(Request $request)
    {
        $rawKeyword = strtolower(trim($request->query('s', 'ikan'))) ?: 'ikan';

        $indoToEng = [
            'ikan'        => 'fish',
            'udang'       => 'shrimp',
            'udang besar' => 'prawn',
            'kepiting'    => 'crab',
            'cumi'        => 'squid',
            'cumi-cumi'   => 'squid',
            'kerang'      => 'clam',
            'tiram'       => 'oyster',
            'tuna'        => 'tuna',
            'salmon'      => 'salmon',
            'lobster'     => 'lobster',
            'gurita'      => 'octopus',
        ];
        $keyword = $indoToEng[$rawKeyword] ?? $rawKeyword;
        $cacheKey = 'seafood_indo_100_v8_' . $keyword;

        $meals = Cache::remember($cacheKey, 86400, function () use ($keyword) {
            $response = Http::withoutVerifying()
                ->timeout(15)
                ->get("https://www.themealdb.com/api/json/v1/1/search.php?s={$keyword}");

            $rawMeals = array_slice($response->json('meals') ?? [], 0, 10);
            if (empty($rawMeals)) {
                return [];
            }

            foreach ($rawMeals as &$meal) {
                $meal['strMeal']     = $this->toIndonesian($meal['strMeal'] ?? '');
                $meal['strCategory'] = $this->toIndonesian($meal['strCategory'] ?? '');
                $meal['strArea']     = $this->toIndonesian($meal['strArea'] ?? '');

                $finalBahan = [];
                for ($i = 1; $i <= 20; $i++) {
                    $ing = trim($meal["strIngredient{$i}"] ?? '');
                    if ($ing !== '') {
                        $indoIng = $this->toIndonesian($ing);
                        $meal["strIngredient{$i}"] = $indoIng;
                        $finalBahan[] = $indoIng;
                    }
                }
                $meal['bahan_utama'] = !empty($finalBahan) ? implode(', ', $finalBahan) : '-';
                $meal['strInstructions'] = $this->translateLongText($meal['strInstructions'] ?? '');
            }

            return $rawMeals;
        });

        return response()->json([
            'status'  => true,
            'message' => 'Data menu seafood Bahasa Indonesia berhasil diambil',
            'data'    => $meals,
        ], 200);
    }

    // Penerjemah Utama (Google Translate + Kamus Offline Otomatis sebagai jaminan)
    private function toIndonesian(string $text): string
    {
        if (trim($text) === '') {
            return $text;
        }

        // 1. Coba Google Translate API terlebih dahulu
        try {
            $res = Http::withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                ])
                ->timeout(6)
                ->get('https://translate.googleapis.com/translate_a/single', [
                    'client' => 'gtx',
                    'sl'     => 'en',
                    'tl'     => 'id',
                    'dt'     => 't',
                    'q'      => $text,
                ]);

            if ($res->successful()) {
                $decoded = $res->json();
                $out = '';
                if (isset($decoded[0]) && is_array($decoded[0])) {
                    foreach ($decoded[0] as $part) {
                        if (isset($part[0])) {
                            $out .= $part[0];
                        }
                    }
                }
                // Jika hasil berbeda dari teks Inggris, langsung kembalikan
                if (trim($out) !== '' && strtolower(trim($out)) !== strtolower(trim($text))) {
                    return trim($out);
                }
            }
        } catch (\Throwable $e) {
            // Lanjut ke kamus offline jika koneksi Google Translate diblokir
        }

        // 2. Kamus Terjemahan Offline Lengkap (Judul, Negara, Bahan, Instruksi)
        return $this->offlineTranslate($text);
    }
    private function translateLongText(string $text): string
    {
        if (trim($text) === '') {
            return $text;
        }

        // Pecah per baris/paragraf supaya tidak melebihi batas karakter request
        $paragraphs = preg_split('/\r\n|\r|\n/', $text);
        $translatedParagraphs = [];

        foreach ($paragraphs as $para) {
            $clean = trim($para);
            if ($clean === '') {
                continue;
            }

            $translated = null;
            try {
                // Gunakan POST asForm agar teks panjang tidak terpotong batas URL GET
                $res = Http::withoutVerifying()
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                    ])
                    ->timeout(10)
                    ->asForm()
                    ->post('https://translate.googleapis.com/translate_a/single?client=gtx&sl=en&tl=id&dt=t', [
                        'q' => $clean,
                    ]);

                if ($res->successful()) {
                    $decoded = $res->json();
                    $out = '';
                    if (isset($decoded[0]) && is_array($decoded[0])) {
                        foreach ($decoded[0] as $part) {
                            if (isset($part[0])) {
                                $out .= $part[0];
                            }
                        }
                    }
                    if (trim($out) !== '') {
                        $translated = trim($out);
                    }
                }
            } catch (\Throwable $e) {
                // Lanjut fallback jika gagal
            }

            $translatedParagraphs[] = $translated ?? $this->offlineTranslate($clean);
        }

        return implode("\n", $translatedParagraphs);
    }

    private function offlineTranslate(string $text): string
    {
        $dictionary = [
            // Kategori & Negara
            'Seafood'       => 'Hidangan Laut',
            'British'       => 'Inggris',
            'Portuguese'    => 'Portugis',
            'Japanese'      => 'Jepang',
            'American'      => 'Amerika',
            'Chinese'       => 'Tiongkok',
            'Thai'          => 'Thailand',
            'Malaysian'     => 'Malaysia',
            'Italian'       => 'Italia',
            'French'        => 'Prancis',
            'Indian'        => 'India',
            'Mexican'       => 'Meksiko',
            'Spanish'       => 'Spanyol',
            'Vietnamese'    => 'Vietnam',
            'Korean'        => 'Korea',

            // Nama Menu Populer
            'Fish pie'                  => 'Pai Ikan Panggang',
            'Three Fish Pie'            => 'Pai Tiga Jenis Ikan',
            'Fish fofos'                => 'Kroket Ikan Fofos',
            'Fish Stew with Rouille'    => 'Sup Ikan dengan Saus Rouille',
            'Escovitch Fish'            => 'Ikan Goreng Acar Escovitch',
            'Baked salmon with fennel & tomatoes' => 'Salmon Panggang Adas & Tomat',
            'Honey Teriyaki Salmon'     => 'Salmon Teriyaki Madu',
            'Salmon Prawn Risotto'      => 'Risotto Salmon & Udang',
            'Salmon Avocado Salad'      => 'Salad Salmon Alpukat',
            'Grilled Portuguese sardines' => 'Sarden Panggang Ala Portugis',
            'Shrimp Chow Fun'           => 'Kwetiau Goreng Udang',
            'Cajun spiced fish tacos'   => 'Taco Ikan Bumbu Cajun',
            'Kedgeree'                  => 'Nasi Kari Ikan Kedgeree',
            'Saltfish and Ackee'        => 'Ikan Asin Tumis Ackee',
            'Recheado Masala Fish'      => 'Ikan Bumbu Masala Pedas',
            'Laksa King Prawn Noodles'  => 'Mie Laksa Udang Besar',
            'Kung Po Prawns'            => 'Udang Saus Kung Pao',
            'Prawn & Fennel Bisque'     => 'Sup Krim Udang & Adas',

            // Bahan-bahan Masakan
            'Floury Potatoes'       => 'Kentang Tepung',
            'Potatoes'              => 'Kentang',
            'Olive Oil'             => 'Minyak Zaitun',
            'Vegetable Oil'         => 'Minyak Sayur',
            'Sunflower Oil'         => 'Minyak Bunga Matahari',
            'Sesame Oil'            => 'Minyak Wijen',
            'Semi-skimmed Milk'     => 'Susu Rendah Lemak',
            'Milk'                  => 'Susu Cair',
            'White Fish Fillets'    => 'Fillet Ikan Putih',
            'White Fish'            => 'Ikan Putih',
            'Plain flour'           => 'Tepung Terigu',
            'Flour'                 => 'Tepung Terigu',
            'Nutmeg'                => 'Biji Pala',
            'Haddock'               => 'Ikan Haddock',
            'Green Chilli'          => 'Cabai Hijau',
            'Red Chilli'            => 'Cabai Merah',
            'Chilli Powder'         => 'Bubuk Cabai',
            'Coriander'             => 'Ketumbar',
            'Cumin Seeds'           => 'Biji Jintan',
            'Cumin'                 => 'Jintan',
            'Butter'                => 'Mentega',
            'Gruyere'               => 'Keju Gruyere',
            'Cheddar Cheese'        => 'Keju Cheddar',
            'Parmesan Cheese'       => 'Keju Parmesan',
            'Leek'                  => 'Daun Bawang Prei',
            'Spring Onions'         => 'Daun Bawang',
            'Onion'                 => 'Bawang Bombay',
            'Onions'                => 'Bawang Bombay',
            'Red Onion'             => 'Bawang Merah Besar',
            'Garlic'                => 'Bawang Putih',
            'Garlic Clove'          => 'Siung Bawang Putih',
            'Ginger'                => 'Jahe',
            'Salmon'                => 'Ikan Salmon',
            'Prawns'                => 'Udang Besar',
            'King Prawns'           => 'Udang Raja',
            'Shrimp'                => 'Udang',
            'Crab'                  => 'Kepiting',
            'Squid'                 => 'Cumi-Cumi',
            'Salt'                  => 'Garam',
            'Black Pepper'          => 'Lada Hitam',
            'Pepper'                => 'Merica',
            'Sugar'                 => 'Gula Pasir',
            'Brown Sugar'           => 'Gula Merah',
            'Honey'                 => 'Madu',
            'Soy Sauce'             => 'Kecap Asin',
            'Lemon Juice'           => 'Air Perasan Lemon',
            'Lemon'                 => 'Buah Lemon',
            'Lime'                  => 'Jeruk Nipis',
            'Tomatoes'              => 'Buah Tomat',
            'Cherry Tomatoes'       => 'Tomat Ceri',
            'Tomato Puree'          => 'Pasta Tomat',
            'Egg'                   => 'Telur Ayam',
            'Eggs'                  => 'Telur Ayam',
            'Water'                 => 'Air Matang',
            'Fish Stock'            => 'Kaldu Ikan',
            'Chicken Stock'         => 'Kaldu Ayam',
            'Vegetable Stock'       => 'Kaldu Sayur',
            'Double Cream'          => 'Krim Kental',
            'Heavy Cream'           => 'Krim Kental',
            'Coconut Milk'          => 'Santan Kelapa',
            'Parsley'               => 'Daun Peterseli',
            'Dill'                  => 'Daun Adas Sowa',
            'Fennel'                => 'Adas',
            'Bay Leaf'              => 'Daun Salam',
            'Turmeric'              => 'Kunyit',
            'Paprika'               => 'Bubuk Paprika',
            'Rice'                  => 'Beras Putih',
            'Noodles'               => 'Mie Telur',
            'Avocado'               => 'Buah Alpukat',
            'Breadcrumbs'           => 'Tepung Roti',

            // Frasa Cara Memasak
            'Put the potatoes in a large pan of cold salted water and bring to the boil.' => 'Masukkan kentang ke dalam panci besar berisi air garam dingin lalu didihkan.',
            'Lower the heat, cover, then simmer gently for 15 minutes until tender.' => 'Kecilkan api, tutup panci, lalu rebus perlahan selama 15 menit hingga kentang empuk.',
            'Drain, then return to the pan over a low heat for 30 seconds to drive off any excess water.' => 'Tiriskan airnya, lalu kembalikan ke panci di atas api kecil selama 30 detik agar sisa air menguap.',
            'Mash with 1 tbsp olive oil, then season.' => 'Haluskan kentang bersama 1 sdm minyak zaitun, lalu bumbui secukupnya.',
            'Meanwhile put the milk in a large sauté pan, add the fish and bring to the boil.' => 'Sementara itu, tuang susu ke wajan besar, masukkan ikan lalu masak hingga mendidih.',
            'Remove from the heat, cover and stand for 3 minutes.' => 'Angkat dari kompor, tutup wajan, dan diamkan selama 3 menit.',
            'Preheat the oven to' => 'Panaskan oven hingga suhu',
            'Season with salt and pepper' => 'Bumbui dengan garam dan merica',
            'Serve hot' => 'Sajikan selagi hangat',
            'Serve immediately' => 'Sajikan segera',
            'Bring to the boil' => 'Masak hingga mendidih',
            'simmer for' => 'masak dengan api kecil selama',
            'minutes' => 'menit',
            'seconds' => 'detik',
            'tablespoon' => 'sendok makan',
            'teaspoon' => 'sendok teh',
            'tbsp' => 'sdm',
            'tsp' => 'sdt',
            'Heat the oil in a large pan' => 'Panaskan minyak di dalam wajan besar',
            'Add the onion and garlic' => 'Masukkan bawang bombay dan bawang putih',
            'fry for' => 'tumis selama',
            'until golden brown' => 'hingga berwarna cokelat keemasan',
            'until tender' => 'hingga empuk',
            'Drain well' => 'Tiriskan hingga kering',
        ];

        // Cek kecocokan persis (case-insensitive)
        foreach ($dictionary as $en => $id) {
            if (strcasecmp(trim($text), $en) === 0) {
                return $id;
            }
        }

        // Ganti frasa/kata di dalam kalimat panjang (seperti cara memasak & nama menu)
        $result = $text;
        // Urutkan dari frasa terpanjang ke terpendek agar tidak tertimpa sebagian
        uksort($dictionary, fn($a, $b) => strlen($b) <=> strlen($a));

        foreach ($dictionary as $en => $id) {
            $result = preg_replace('/\b' . preg_quote($en, '/') . '\b/i', $id, $result);
        }

        return $result;
    }

    // Proxy gambar TheMealDB
    public function mealImage(Request $request)
    {
        $url = $request->query('url');
        if (!$url || !str_starts_with($url, 'https://www.themealdb.com/')) {
            abort(404);
        }

        $res = Http::withoutVerifying()->timeout(10)->get($url);
        return response($res->body(), 200)
            ->header('Content-Type', $res->header('Content-Type') ?? 'image/jpeg')
            ->header('Access-Control-Allow-Origin', '*');
    }

    // 2. TABEL INDUK: Ambil semua tempat milik user yang login
    public function indexRestaurants(Request $request)
    {
        $restaurants = Restaurant::with('seafoodLists')
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return response()->json([
            'status'  => true,
            'message' => 'Daftar tempat berhasil diambil',
            'data'    => $restaurants,
        ], 200);
    }

    // 3. TABEL INDUK: Tambah tempat baru milik user yang login
    public function storeRestaurant(Request $request)
    {
        $validated = $request->validate([
            'nama_tempat' => 'required|string|max:255',
            'kategori'    => 'required|string|max:100',
            'alamat'      => 'nullable|string',
        ]);

        $restaurant = Restaurant::create([
            'user_id'     => $request->user()->id,
            'nama_tempat' => $validated['nama_tempat'],
            'kategori'    => $validated['kategori'],
            'alamat'      => $validated['alamat'] ?? null,
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Tempat berhasil ditambahkan',
            'data'    => $restaurant,
        ], 201);
    }

    // 4. TABEL INDUK: Update tempat milik user yang login
    public function updateRestaurant(Request $request, $id)
    {
        $restaurant = Restaurant::where('user_id', $request->user()->id)->findOrFail($id);

        $validated = $request->validate([
            'nama_tempat' => 'required|string|max:255',
            'kategori'    => 'required|string|max:100',
            'alamat'      => 'nullable|string',
        ]);

        $restaurant->update($validated);

        return response()->json([
            'status'  => true,
            'message' => 'Tempat berhasil diperbarui',
            'data'    => $restaurant,
        ], 200);
    }

    // 5. TABEL INDUK: Hapus tempat milik user yang login
    public function destroyRestaurant(Request $request, $id)
    {
        $restaurant = Restaurant::where('user_id', $request->user()->id)->findOrFail($id);
        $restaurant->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Tempat berhasil dihapus',
        ], 200);
    }

    // 6. TABEL ANAK: Ambil daftar planner milik user yang login
    public function indexPlanners(Request $request)
    {
        $planners = SeafoodList::with('restaurant')
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return response()->json([
            'status'  => true,
            'message' => 'Daftar seafood planner berhasil diambil',
            'data'    => $planners,
        ], 200);
    }

    // 7. TABEL ANAK: Simpan menu ke planner
    public function storePlanner(Request $request)
    {
        $validated = $request->validate([
            'restaurant_id' => 'required|exists:restaurants,id',
            'nama_menu'     => 'required|string|max:255',
            'bahan_utama'   => 'required|string|max:255',
            'cara_memasak'  => 'nullable|string',
            'catatan'       => 'nullable|string',
            'foto'          => 'nullable|string',
            'foto_file'     => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        $restaurant = Restaurant::where('user_id', $request->user()->id)
            ->findOrFail($validated['restaurant_id']);

        $fotoPath = $request->foto;

        if ($request->hasFile('foto_file')) {
            $stored = $request->file('foto_file')->store('seafood', 'public');
            $fotoPath = asset('storage/' . $stored);
        }

        $planner = SeafoodList::create([
            'user_id'       => $request->user()->id,
            'restaurant_id' => $restaurant->id,
            'nama_menu'     => $validated['nama_menu'],
            'foto'          => $fotoPath,
            'bahan_utama'   => $validated['bahan_utama'],
            'cara_memasak'  => $validated['cara_memasak'] ?? null,
            'catatan'       => $validated['catatan'] ?? null,
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Menu berhasil disimpan ke planner',
            'data'    => $planner->load('restaurant'),
        ], 201);
    }

    // 8. TABEL ANAK: Update planner
    public function updatePlanner(Request $request, $id)
    {
        $planner = SeafoodList::where('user_id', $request->user()->id)->findOrFail($id);

        $validated = $request->validate([
            'restaurant_id' => 'sometimes|exists:restaurants,id',
            'nama_menu'     => 'sometimes|string|max:255',
            'bahan_utama'   => 'sometimes|string|max:255',
            'cara_memasak'  => 'nullable|string',
            'catatan'       => 'nullable|string',
            'foto'          => 'nullable|string',
        ]);

        $planner->update($validated);

        return response()->json([
            'status'  => true,
            'message' => 'Planner berhasil diperbarui',
            'data'    => $planner->load('restaurant'),
        ], 200);
    }

    // 9. TABEL ANAK: Hapus planner
    public function destroyPlanner(Request $request, $id)
    {
        $planner = SeafoodList::where('user_id', $request->user()->id)->findOrFail($id);
        $planner->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Menu berhasil dihapus dari planner',
        ], 200);
    }
}