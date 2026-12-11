<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, array{string, float, float, int}> */
    private const LOCATIONS = [
        '000000' => ['Titik absensi Kantor Pusat', -6.9752363, 110.4158259, 99],
        '000001' => ['Titik absensi Kantor Wilayah Semarang', -6.9003900, 110.6285000, 100],
        '000002' => ['Titik absensi Kantor Wilayah Solo Raya', -7.6471590, 110.8339467, 100],
        '000003' => ['Titik absensi Kantor Wilayah Banyumas', -7.3970920, 109.6965770, 99],
        '000004' => ['Titik absensi Kantor Wilayah Pekalongan', -6.9761820, 109.1274390, 100],
        '000005' => ['Titik absensi Kantor Imam Bonjol', -6.9765283, 110.4124368, 100],
        '001000' => ['Titik absensi Kc. Utama', -6.9752363, 110.4158259, 99],
        '002000' => ['Titik absensi Kc. Rembang', -6.7141360, 111.3435250, 100],
        '002001' => ['Titik absensi KanKas Bulu (off)', -6.8594981, 111.4063511, 100],
        '002002' => ['Titik absensi KanKas Sumber', -6.7976370, 111.2569000, 100],
        '002003' => ['Titik absensi KanKas TPI', -6.7040770, 111.3390200, 100],
        '002004' => ['Titik absensi KanKas Kaliori', -6.7036180, 111.2449890, 100],
        '003000' => ['Titik absensi Kc. Pati', -6.7530030, 111.0396040, 100],
        '003001' => ['Titik absensi Kankas Tayu', -6.5403604, 111.0542620, 100],
        '004000' => ['Titik absensi Kc. Demak', -6.9003900, 110.6285000, 100],
        '004001' => ['Titik absensi KanKas Dempet', -6.9531100, 110.6954000, 100],
        '004002' => ['Titik absensi KanKas Bonang', -6.8430000, 110.5736000, 100],
        '004003' => ['Titik absensi KanKas Guntur', -6.9775000, 110.6152000, 100],
        '004004' => ['Titik absensi KanKas Karanganyar', -6.8562800, 110.7917000, 100],
        '004005' => ['Titik absensi KanKas Kebonagung', -7.0187380, 110.6955540, 100],
        '005000' => ['Titik absensi Kc. Kendal', -6.9230357, 110.1762981, 100],
        '005001' => ['Titik absensi KanKas Weleri', -6.9720660, 110.0676670, 100],
        '006000' => ['Titik absensi Kc. Salatiga', -7.3219860, 110.4956500, 100],
        '007000' => ['Titik absensi Kc. Semarang', -7.4074383, 110.5164221, 100],
        '007001' => ['Titik absensi KanKas Suruh', -7.3678921, 110.5670957, 100],
        '007002' => ['Titik absensi KanKas Sidoharjo', -7.4072682, 110.5935170, 100],
        '007003' => ['Titik absensi KanKas Kaliwungu', -7.4618649, 110.6164045, 99],
        '007004' => ['Titik absensi KanKas Getasan', -7.3752021, 110.4353496, 99],
        '007005' => ['Titik absensi KanKas Pabelan', -7.2964900, 110.5120310, 99],
        '007006' => ['Titik absensi KanKas Tengaran', -7.4199730, 110.5238851, 100],
        '008000' => ['Titik absensi Kc. Wonogiri', -7.8122414, 110.9369041, 99],
        '008001' => ['Titik absensi KanKas Eromoko', -7.9670366, 110.8437937, 100],
        '008002' => ['Titik absensi KanKas Pracimantoro', -8.0493440, 110.8110600, 99],
        '008003' => ['Titik absensi KanKas Wuryantoro', -7.9085186, 110.8631962, 100],
        '008004' => ['Titik absensi KanKas Manyaran', -7.8281641, 110.8109524, 100],
        '008005' => ['Titik absensi KanKas Selogiri', -7.7798220, 110.8918180, 100],
        '008006' => ['Titik absensi KanKas Sidoharjo', -7.8219079, 111.0667151, 100],
        '008007' => ['Titik absensi KanKas Jatisrono', -7.8266990, 111.1289910, 100],
        '008008' => ['Titik absensi KanKas Kismantoro', -7.8906855, 111.2553798, 100],
        '008009' => ['Titik absensi KanKas Bulukerto', -7.7893052, 111.2421778, 100],
        '008010' => ['Titik absensi KanKas Nguntoronadi', -7.9217480, 110.9514830, 100],
        '009000' => ['Titik absensi Kc. Kota Surakarta', -7.5688250, 110.8303230, 100],
        '010000' => ['Titik absensi Kc. Karanganyar', -7.5999380, 110.9609316, 99],
        '010001' => ['Titik absensi KanKas Karanganyar', -7.5960577, 110.9442243, 100],
        '010002' => ['Titik absensi KanKas Kebakkramat', -7.5312389, 110.8989554, 100],
        '010003' => ['Titik absensi KanKas Gondangrejo', -7.4678144, 110.8066918, 100],
        '010004' => ['Titik absensi KanKas Mojogedang', -7.5728613, 111.0208957, 100],
        '010005' => ['Titik absensi KanKas Kerjo', -7.5367627, 111.0596408, 100],
        '010006' => ['Titik absensi KanKas Jatipuro', -7.7537416, 111.0122892, 100],
        '011000' => ['Titik absensi Kc. Sukoharjo', -7.6471590, 110.8339467, 99],
        '011001' => ['Titik absensi KanKas Gatak', -7.5905977, 110.7449818, 100],
        '011002' => ['Titik absensi KanKas Nguter', -7.7322117, 110.8707039, 100],
        '011003' => ['Titik absensi KanKas Bulu', -7.7640360, 110.8329960, 100],
        '011004' => ['Titik absensi KanKas Tawangsari', -7.7366965, 110.7960939, 100],
        '011005' => ['Titik absensi KanKas Weru', -7.7594856, 110.7600616, 100],
        '012000' => ['Titik absensi Kc. Sragen', -7.3994254, 110.9255683, 100],
        '012001' => ['Titik absensi KanKas Gesi', -7.3349560, 111.0066375, 100],
        '012002' => ['Titik absensi KanKas Ngrampal', -7.4048881, 111.0556697, 100],
        '012003' => ['Titik absensi KanKas Mondokan', -7.3180500, 110.9410227, 100],
        '012004' => ['Titik absensi KanKas Sumberlawang', -7.3314100, 110.8585050, 100],
        '012005' => ['Titik absensi KanKas Sambungmacan', -7.3639280, 111.1330120, 100],
        '013000' => ['Titik absensi Kc. Boyolali', -7.5355940, 110.6007110, 100],
        '013001' => ['Titik absensi Kankas Mojosongo', -7.5371875, 110.6367656, 100],
        '014000' => ['Titik absensi Kc. Magelang', -7.5068083, 110.2176666, 100],
        '014001' => ['Titik absensi KanKas Tempuran', -7.5495121, 110.1610808, 100],
        '014002' => ['Titik absensi KanKas Bandongan', -7.4655527, 110.1876784, 100],
        '014003' => ['Titik absensi KanKas Secang', -7.4216646, 110.2321319, 100],
        '014004' => ['Titik absensi KanKas Ngablak', -7.4025878, 110.3991182, 100],
        '015000' => ['Titik absensi Kc. Wonosobo', -7.3875791, 109.9664001, 100],
        '015001' => ['Titik absensi KanKas Kalikajar', -7.4152610, 109.9714950, 100],
        '015002' => ['Titik absensi KanKas Mojotengah', -7.3271850, 109.9030190, 100],
        '015003' => ['Titik absensi KanKas Kepil', -7.5237780, 110.0041810, 100],
        '016000' => ['Titik absensi Kc. Purworejo', -7.7237700, 109.8691220, 100],
        '017000' => ['Titik absensi Kc. Kebumen', -7.6614430, 109.6085290, 100],
        '017001' => ['Titik absensi KanKas Buluspesantren', -7.7661250, 109.6687690, 100],
        '018000' => ['Titik absensi Kc. Banjarnegara', -7.3970920, 109.6965770, 100],
        '018001' => ['Titik absensi KanKas Pasar Wage', -7.3995010, 109.6844750, 100],
        '018002' => ['Titik absensi KanKas Bawang', -7.3995290, 109.6270380, 100],
        '018003' => ['Titik absensi KanKas Sigaluh', -7.3966934, 109.7674848, 100],
        '018004' => ['Titik absensi KanKas Batur', -7.2067320, 109.8274360, 100],
        '019000' => ['Titik absensi Kc. Purbalingga', -7.3222648, 109.4668734, 100],
        '020000' => ['Titik absensi Kc. Banyumas', -7.4485400, 109.2471700, 100],
        '020001' => ['Titik absensi KanKas Patikraja', -7.4873500, 109.2140400, 100],
        '020002' => ['Titik absensi KanKas Sumbang', -7.3889400, 109.2794200, 100],
        '021000' => ['Titik absensi Kc. Cilacap', -7.5654010, 109.1899250, 100],
        '021001' => ['Titik absensi KanKas Cilacap Selatan', -7.7210890, 109.0158330, 100],
        '021002' => ['Titik absensi KanKas Sentolokawat', -7.7217620, 109.0222850, 100],
        '021003' => ['Titik absensi KanKas Kawunganten', -7.5907307, 108.9165782, 100],
        '021004' => ['Titik absensi KanKas Kesugihan', -7.6593916, 109.1131713, 100],
        '022000' => ['Titik absensi Kc. Tegal', -6.9761820, 109.1274390, 100],
        '022001' => ['Titik absensi KanKas Slawi', -6.9819319, 109.1420333, 100],
        '022002' => ['Titik absensi KanKas Kedungbanteng', -6.9426920, 109.2080250, 100],
        '022003' => ['Titik absensi KanKas Balapulang', -7.0554250, 109.0985560, 100],
        '022004' => ['Titik absensi KanKas Lebaksiu', -7.0459810, 109.1356420, 100],
        '022005' => ['Titik absensi KanKas Pangkah', -6.9814320, 109.1697770, 100],
        '022006' => ['Titik absensi KanKas Tarub', -6.9266520, 109.1861000, 100],
        '022007' => ['Titik absensi KanKas Jatinegara', -7.0615270, 109.2451520, 100],
        '022008' => ['Titik absensi KanKas Warureja', -6.9222180, 109.3240530, 100],
        '022009' => ['Titik absensi KanKas Bumijawa', -7.1678580, 109.1299420, 100],
        '022010' => ['Titik absensi KanKas Suradadi', -6.8748380, 109.2782180, 100],
        '022011' => ['Titik absensi KanKas Margasari', -7.0929910, 109.0248680, 100],
        '022012' => ['Titik absensi KanKas Pagerbarang', -7.0055150, 109.0561070, 100],
        '023000' => ['Titik absensi Kc. Brebes', -6.8741640, 109.0448530, 100],
        '023001' => ['Titik absensi KanKas Losari', -6.8504530, 108.8159390, 100],
        '023002' => ['Titik absensi KanKas Tanjung', -6.8878330, 108.8855830, 100],
        '023003' => ['Titik absensi KanKas jatibarang', -6.9557312, 109.0500372, 100],
        '023004' => ['Titik absensi KanKas Wanasari', -6.8649130, 108.9996680, 100],
        '023005' => ['Titik absensi KanKas Salem', -7.1827244, 108.8031079, 100],
        '023006' => ['Titik absensi KanKas Tonjong', -7.1836020, 109.0145860, 100],
        '023007' => ['Titik absensi KanKas Ketanggungan', -6.9401850, 108.8883250, 100],
        '023008' => ['Titik absensi KanKas Kersana', -6.9295350, 108.8686190, 100],
        '023009' => ['Titik absensi KanKas Paguyangan', -7.3004357, 109.0378423, 100],
        '023010' => ['Titik absensi KanKas Larangan', -7.0007850, 108.9480080, 100],
        '023011' => ['Titik absensi KanKas Bantarkawung', -7.2123140, 108.9148440, 100],
        '023012' => ['Titik absensi KanKas Songgom', -6.9925800, 109.0245160, 100],
        '024000' => ['Titik absensi Kc. Kota Tegal', -6.8581810, 109.1301370, 100],
        '024001' => ['Titik absensi KanKas Tegal Timur', -6.8800440, 109.1420270, 100],
        '024002' => ['Titik absensi KanKas Tegal Selatan', -6.8836923, 109.1288441, 100],
        '024003' => ['Titik absensi KanKas TPI', -6.8521615, 109.1269954, 100],
        '025000' => ['Titik absensi Kc. Pemalang', -6.8898433, 109.3787652, 100],
        '025001' => ['Titik absensi KanKas Comal', -6.9047430, 109.5323260, 100],
        '025002' => ['Titik absensi KanKas Ampelgading', -6.9232960, 109.5103130, 100],
        '025003' => ['Titik absensi KanKas Bodeh', -6.9555470, 109.5076940, 100],
        '025004' => ['Titik absensi KanKas Randudongkal', -7.1044360, 109.3275980, 100],
        '025005' => ['Titik absensi KanKas Belik', -7.1839023, 109.3294143, 100],
        '025006' => ['Titik absensi KanKas Pulosari', -7.1699450, 109.2647970, 100],
        '026000' => ['Titik absensi Kc. Kota Pekalongan', -6.8906600, 109.6671640, 100],
        '026001' => ['Titik absensi KanKas Pekalongan Selatan', -6.9274330, 109.6798950, 100],
        '026002' => ['Titik absensi KanKas Pekalongan timur', -6.8944630, 109.6819360, 100],
        '027000' => ['Titik absensi Kc. Pekalongan', -7.0366031, 109.5759534, 100],
        '027001' => ['Titik absensi KanKas Kandangserang', -7.1193610, 109.5190560, 100],
        '027002' => ['Titik absensi KanKas Talun', -7.0071940, 109.7212780, 100],
        '027003' => ['Titik absensi KanKas Buaran', -6.9338342, 109.6539772, 100],
        '027004' => ['Titik absensi KanKas Petungkriyono', -7.1495830, 109.7397500, 100],
        '027005' => ['Titik absensi KanKas Paninggaran', -7.1676371, 109.5805082, 100],
        '028000' => ['Titik absensi Kc. Batang', -7.0322710, 109.7985700, 100],
        '028001' => ['Titik absensi KanKas Warungasem', -6.9428220, 109.6839330, 100],
        '028002' => ['Titik absensi KanKas Blado', -7.0684290, 109.8339100, 100],
        '028003' => ['Titik absensi KanKas Tersono', -7.0242880, 109.9646420, 100],
        '028004' => ['Titik absensi KanKas Subah', -6.9725096, 109.8727881, 100],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $offices = DB::table('offices')->whereNull('deleted_at')
                ->whereIn('code', array_map('strval', array_keys(self::LOCATIONS)))
                ->pluck('id', 'code');
            if ($offices->isEmpty()) {
                return;
            }

            $pointsByOffice = DB::table('attendance_locations')->whereIn('office_id', $offices->values())
                ->where('assignment_only', false)->orderBy('id')->lockForUpdate()->get()->groupBy('office_id');
            $updated = 0;
            $unchanged = 0;
            $missing = [];
            $ambiguous = [];
            foreach (self::LOCATIONS as $code => [$name, $latitude, $longitude, $radius]) {
                $officeId = $offices->get($code);
                $points = $officeId === null ? null : $pointsByOffice->get($officeId);
                if ($points === null) {
                    $missing[] = (string) $code;

                    continue;
                }
                if ($points->count() > 1) {
                    $points = $points->whereStrict('name', $name);
                    if ($points->count() > 1) {
                        $points = $points->filter(fn (object $point): bool => $this->matchesCoordinates($point, $latitude, $longitude));
                    }
                }
                if ($points->count() !== 1) {
                    $ambiguous[] = (string) $code;

                    continue;
                }

                $point = $points->first();
                if ($this->matchesCoordinates($point, $latitude, $longitude) && (int) $point->radius_m === $radius) {
                    $unchanged++;

                    continue;
                }
                DB::table('attendance_locations')->where('id', $point->id)->update([
                    'latitude' => $latitude, 'longitude' => $longitude, 'radius_m' => $radius, 'updated_at' => now(),
                ]);
                $updated++;
            }

            DB::table('audit_logs')->insert([
                'user_id' => null,
                'action' => 'office.coordinates.refresh_from_export',
                'subject' => 'cabang-dan-kantor (1).xlsx',
                'changes' => json_encode([
                    'updated' => $updated, 'unchanged' => $unchanged,
                    'without_existing_location' => $missing, 'ambiguous_location' => $ambiguous,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    private function matchesCoordinates(object $point, float $latitude, float $longitude): bool
    {
        return (float) $point->latitude === $latitude && (float) $point->longitude === $longitude;
    }

    public function down(): void
    {
        throw new RuntimeException('Koordinat sebelum pembaruan hanya dapat dipulihkan dari cadangan database.');
    }
};
