# Reengineering cafe-pos — Tahap 1, 2-A, 2-B, 2-C

Branch kerja: `reengineering-epl`. Titik awal: commit `17c8a11`. Tahap 1 dan 2-A tidak mengubah `app/`, `database/`, `routes/`, `config/`, `resources/` — hanya menambah `docs/` dan `tests/`. Tahap 2-B adalah batch kode produksi PERTAMA: memindahkan 10 kelas `app/Services` yang sebelumnya datar ke lima area (`Reporting`, `Orders`, `Inventory`, `Payments`, `Support`) — HANYA pemindahan berkas + namespace + referensi, tanpa perubahan logika, nama method, atau static→instance. Tahap 2-C mengubah 6 dari 10 service (lihat C.2-C) dari static menjadi ber-instance (DI) — HANYA hapus `static`, ganti `static::`/`self::` ke `$this->`, dan ubah cara pemanggil me-resolve instance; tidak ada perubahan logika, nama method, visibilitas, parameter, atau nilai kembalian. Referensi class di bagian A dan diagram Mermaid di bawah ini mencerminkan namespace/gaya panggilan SAAT ditulis (Tahap 1/2-A, sebelum 2-B/2-C) dan sengaja tidak ditulis ulang agar tetap jadi rekaman historis yang akurat; struktur dan gaya panggilan terkini ada di bagian C.2-B, C.2-C, dan D.

## A. Reverse engineering

### A.1 Peta lapisan (verifikasi via `find`, lihat D.3)

```mermaid
flowchart TD
  CreateOrder --> OrderDetailsForm & OrderItemsRepeater
  EditOrder --> OrderForm --> OrderDetailsForm & OrderItemsRepeater & OrderPaymentsRepeater
  OrderItemsRepeater --> OrderFormValidator
  OrderPaymentsRepeater -- "Filament relationship() langsung, TANPA PaymentSettlementService" --> PaymentModel[Payment]
  InvoicePdf["resources/views/invoice.blade.php"] -- "getPaidAmount, getChangeAmount (baca saja)" --> PaymentSettlementService
  InvoicePdf --> PaymentModel
  StatsOverviewWidget --> StatsOverviewCalculator --> OrderModel[Order] & CustomerModel[Customer]
  OrdersChart & CustomersChart --> ChartDataService --> OrderModel & CustomerModel
  OrderStats --> OrderStatsCalculator --> OrderModel
  OrderModel -. "ObservedBy" .-> OrderObserver
  OrderObserver --> OrderCalculationService --> OrderModel
  OrderObserver --> InventoryService --> ProductModel[Product]
  AppServiceProvider --> FilamentConfigurationService
  CategoryExporter & ProductExporter & CategoryImporter & ProductImporter --> NotificationBodyBuilder
```

Catatan atas diagram Tahap 1: klaim "`PaymentSettlementService` 0 pemanggil di `app/`" **dibantah sebagian** — lihat A.3 dan tabel verifikasi di bawah. `getPaidAmount`/`getChangeAmount` dipakai di `resources/views/invoice.blade.php`, bukan di `app/`, sehingga tidak tertangkap pencarian Tahap 1 yang hanya menyisir `app/` dan `tests/`.

### A.2 Siklus hidup Order (tidak berubah dari Tahap 1, sudah diverifikasi ulang)

1. `CreateOrder` (wizard 2 langkah) → status default `new`.
2. `OrderObserver::saving()` (`app/Observers/OrderObserver.php:11-14`) → `OrderCalculationService::calculateTotalPrice()` setiap kali `Order` disimpan (termasuk lewat `OrderItem::booted()::saved/deleted` yang memanggil `$item->order?->touch()`, `app/Models/OrderItem.php:65-66`).
3. `OrderObserver::saved()` (baris 16-18) → `InventoryService::adjustForOrderSaved()`, hanya bertindak jika `status` berubah (`isDirty('status')`). Transisi `consumesStock()` (`app/Enums/OrderStatus.php:52-58`): `New→Processing/Completed` = kurangi stok; `Processing/Completed→Cancelled` = kembalikan stok.
4. Pembayaran: `OrderPaymentsRepeater` (`app/Filament/Resources/Orders/Components/OrderPaymentsRepeater.php:19-20`) menulis langsung ke relasi `payments` lewat Filament `->relationship()` — **tidak lewat** `PaymentSettlementService::addPayment()`. Lihat A.3 untuk detail kesenjangan logika.
5. `OrderObserver::deleting()` (baris 21-23) → `OrderCalculationService::handleOrderDeletion()` menghapus seluruh `payments` milik order (soft-delete cascade).
6. Edit item dikunci kecuali status `New` (`OrderItemsRepeater::itemsAreLocked`, baris 103-106).

### A.3 Temuan dengan status verifikasi (koreksi atas Tahap 1)

| Temuan | File:baris | Status |
|---|---|---|
| `Order::payment()` (hasOne, relasi warisan) **dipakai** untuk eager-load di aksi cetak PDF | `app/Filament/Resources/Orders/Components/OrderTable.php:163` (`$record->load('customer', 'items.product', 'payment')`) | **Terverifikasi dipakai** — klaim Tahap 1 "0 pemanggil" **dibantah**. Namun hasil eager-load `'payment'` (singular) ini **tidak pernah dibaca** di `resources/views/invoice.blade.php` — blade memakai `$order->payments` (plural, tidak ikut di-eager-load pada baris yang sama). Potensi N+1 / eager-load yang salah target, dicatat sebagai temuan baru, **belum diperbaiki**. |
| `Order::payment()` dipakai di tes untuk uji kompatibilitas mundur | `tests/Feature/MultiPaymentTest.php:181` (`$order->payment->id`) | Terverifikasi (tes, bukan produksi) |
| `PaymentSettlementService::getPaidAmount()` dan `::getChangeAmount()` **dipakai di produksi** (nota PDF) | `resources/views/invoice.blade.php:167-169, 204, 212` | **Terverifikasi dipakai** — klaim Tahap 1 "0 pemanggil di app/" **dibantah sebagian**: pencarian Tahap 1 tidak menyisir `resources/`. |
| `PaymentSettlementService::addPayment()`, `::isPaid()`, `::getRemainingAmount()` **tidak dipakai di luar tes** | grep `PaymentSettlementService::` seluruh repo (lihat tabel verifikasi di bawah) | Terverifikasi — hanya dipanggil dari `tests/Unit/PaymentSettlementServiceTest.php`, `tests/Feature/MultiPaymentTest.php`, `tests/Feature/AcceptanceCriteriaTest.php` |
| `InventoryService::adjustForOrderItemChanges()` tidak dipakai produksi | grep seluruh repo | Terverifikasi tetap benar (hanya di `tests/Unit/InventoryStockAdjustmentTest.php`, `tests/Feature/InventoryTrackingTest.php`) |
| `OrderPaymentsRepeater` tidak mereplikasi logika `PaymentSettlementService`: tidak ada `sanitizeReference()`, tidak ada pengecekan `isPaid()`/`getRemainingAmount()` sebelum menyimpan, status payment diisi manual (default `Successful`) tanpa validasi terhadap total pesanan | `app/Filament/Resources/Orders/Components/OrderPaymentsRepeater.php` (seluruh file) vs `app/Services/PaymentSettlementService.php` | Terverifikasi — tidak ada duplikasi logika kalkulasi di form (form tidak menghitung ulang sisa/kembalian sendiri; field "sisa"/"kembalian" tidak ada di form sama sekali, hanya tampil di invoice PDF lewat service) |
| `StatsOverviewCalculator.php:60` (`method.notFound` dari PHPStan) **bukan bug runtime terbukti** | `app/Services/StatsOverviewCalculator.php:49-64`; dibuktikan oleh `tests/Unit/StatsOverviewCalculatorTest.php:67-80` (`test_customer_count_respects_soft_delete_scope_unlike_orders`, LULUS tanpa exception) | **Tidak terbukti sebagai bug** — `notCancelled()` hanya dipanggil pada cabang `$table === self::TABLE_ORDERS` (baris 59-61), di mana `$query` pasti `Builder<Order>` saat runtime. PHPStan tidak bisa menyempitkan union type dari perbandingan string runtime — ini keterbatasan analisis statis, bukan kesalahan kode. **Tidak diperbaiki**, sesuai instruksi. |
| `order_item` (tabel OrderItem): nama tabel, SoftDeletes, duplikat produk | lihat tabel verifikasi di bawah | lihat tabel verifikasi |

### A.4 ERD (tidak berubah dari Tahap 1)

```mermaid
erDiagram
  CATEGORY ||--o{ PRODUCT : "is_visible scope"
  PRODUCT ||--o{ ORDER_ITEM : "tabel: order_item (singular, terverifikasi via artisan tinker)"
  ORDER ||--o{ ORDER_ITEM : contains
  ORDER ||--o{ PAYMENT : "payments() hasMany — dipakai tulis (Repeater) & baca (invoice)"
  ORDER ||--o| PAYMENT : "payment() hasOne — warisan, DIPAKAI (OrderTable.php:163), tidak dibaca balik di invoice"
  CUSTOMER ||--o{ ORDER : places
```

## B. Keputusan target arsitektur

> Diputuskan pada Tahap 2-B, dicatat apa adanya (bukan hasil analisis ulang Claude — ini keputusan pengguna). Eksekusi menyusul di batch-batch berikutnya; belum ada satu pun dari (1)-(7) di bawah yang dieksekusi pada Tahap 2-B ini kecuali (v) yang SUDAH selesai (lihat C.2-B).

1. **Pembayaran**: jalur tulis akan memakai aturan `PaymentSettlementService` (sanitasi referensi + jumlah > 0). **Perubahan perilaku disengaja**: referensi pembayaran akan mulai termasking (lihat `tests/Feature/OrderPaymentsRepeaterPersistenceTest.php` yang memin perilaku SEBELUM perubahan ini — test itu harus diperbarui, bukan dihapus diam-diam, saat keputusan ini dieksekusi). Tanpa UI sisa/kembalian baru. Pembayaran melebihi tagihan tetap diizinkan (perilaku `getChangeAmount()` yang sudah ada dipertahankan).
2. **`Order::payment()` (hasOne)**: eager-load di `app/Filament/Resources/Orders/Components/OrderTable.php:163` diperbaiki dari `'payment'` ke `'payments'` (menutup eager-load salah target yang dicatat di A.3). Relasi `payment()` itu sendiri dihapus dari `app/Models/Order.php` bila `tests/Feature/MultiPaymentTest.php:181` (`test_backward_compatibility_with_existing_single_payment`) terbukti hanya menguji kompatibilitas mundur, bukan jalur yang masih dibutuhkan.
3. **`InventoryService::adjustForOrderItemChanges()`**: dipertahankan (tidak dihapus), didokumentasikan sebagai pengaman domain untuk skenario edit-item-saat-stok-terkonsumsi yang saat ini tidak tercapai lewat UI (`OrderItemsRepeater::itemsAreLocked`), bukan kode mati yang dibuang.
4. **Constraint unik `order_item(order_id, product_id)`**: bersyarat (go/no-go belum final). Hanya dikerjakan setelah ditulis tes yang mencoba membuat dua baris produk sama pada satu pesanan lewat `CreateOrder` (lewat UI, bukan lewat `items()->create()` langsung) untuk memperjelas apakah bentuk repeater benar-benar mencegahnya secara struktural di semua kasus.
5. **DI (dependency injection)**: `InventoryService`, `OrderCalculationService`, `PaymentSettlementService`, `StatsOverviewCalculator`, `OrderStatsCalculator`, `ChartDataService` akan diubah ke instance/constructor-injection. Tetap static: `NotificationBodyBuilder`, `FilamentConfigurationService`. `DateRangeService` menunggu pemeriksaan pemakaian waktu sekarang (apakah perlu `Carbon::now()`/jam sistem yang perlu di-mock) sebelum diputuskan. Tanpa binding eksplisit di `AppServiceProvider` bila auto-resolution container sudah cukup (kelas tanpa interface, constructor sederhana).
6. **Perubahan stok**: `OrderObserver` tetap ada (tidak dihapus), tapi memicu event domain `OrderStatusChanged` (order, status lama, status baru) yang ditangani oleh listener. Listener **sinkron** — bukan karena isi `.env` (`QUEUE_CONNECTION`), tapi karena listener tersebut sengaja TIDAK mengimplementasikan `ShouldQueue`.
7. **Di luar cakupan**: upgrade Filament 5.12 ditunda. `StatsOverviewCalculator.php:60` (`method.notFound` PHPStan) tetap berstatus false positive PHPStan yang sudah diverifikasi (A.3), bukan bug — tidak diperbaiki.

## C. Log langkah

### C.2-B Batch 2-B: kelompokkan `app/Services` yang datar menjadi 5 area

- Smell: Lazy Class Grouping — 10 kelas di `app/Services` (bukti: D.1, hitungan 10 berkas langsung di folder root sebelum batch ini) tidak punya sub-struktur sama sekali, padahal secara domain jelas terbagi 5 area (Reporting, Orders, Inventory, Payments, Support — lihat tabel verifikasi `docs/REENGINEERING.md` bagian A/D Tahap 2-A). Bukan refactoring logika; murni reorganisasi modul sebagai prasyarat sebelum DI (Tahap 2-B butir B.5).
- Teknik: Move Class (lewat `git mv`, riwayat berkas terjaga) + ubah deklarasi `namespace`, satu commit per area, urutan Reporting → Orders → Inventory → Payments → Support.
- File berubah per commit (lihat `git log --stat` untuk rincian lengkap):
  1. `refactor: pindahkan ChartDataService, DateRangeService, OrderStatsCalculator, StatsOverviewCalculator ke App\Services\Reporting` (12 berkas: 4 kelas dipindah + `OrdersChart.php`, `CustomersChart.php`, `OrderStats.php` (widget), `StatsOverviewWidget.php`, `helpers.php`, 3 import tes).
  2. `refactor: pindahkan OrderCalculationService dan OrderFormValidator ke App\Services\Orders` (5 berkas: 2 kelas + `OrderObserver.php`, `OrderItemsRepeater.php`, 1 import tes).
  3. `refactor: pindahkan InventoryService ke App\Services\Inventory` (5 berkas: 1 kelas + `OrderObserver.php`, 3 import tes).
  4. `refactor: pindahkan PaymentSettlementService ke App\Services\Payments` (5 berkas: 1 kelas + `resources/views/invoice.blade.php` (blok `@php`), 3 import tes; Pint sekaligus merapikan 2 FQCN lepas pra-ada di `MultiPaymentTest.php` yang ikut tersentuh `--dirty`, bukan perubahan logika).
  5. `refactor: pindahkan FilamentConfigurationService dan NotificationBodyBuilder ke App\Services\Support` (7 berkas: 2 kelas + `AppServiceProvider.php`, 4 Exporter/Importer; tidak ada import tes karena kedua kelas ini tidak punya test unit tersendiri).
- Tes: 148 lulus (423 assertion) sebelum batch dimulai dan tetap 148 lulus (423 assertion) setelah SETIAP commit (diverifikasi satu per satu, bukan hanya di akhir). Tidak ada tes baru (batch ini murni pemindahan, bukan aktivitas karakterisasi).
- Bukti angka sebelum → sesudah: `app/Services` root 10 berkas kelas → 0 berkas kelas (seluruhnya di 5 subfolder; diverifikasi `find app/Services -maxdepth 1 -name '*.php'` kosong). PHPStan 25 error → 25 error (tidak berubah, diverifikasi tiap commit). Pencarian namespace lama (`App\\Services\\<Kelas>` tanpa subfolder) di seluruh repo di luar `vendor/`: kosong setelah tiap commit.
- Operasi tambahan: `composer dump-autoload --no-scripts` dijalankan SEKALI di akhir (setelah commit ke-5) karena `vendor/composer/autoload_classmap.php` (hasil build classmap teroptimasi sebelumnya, bukan berkas yang dikomit — ada di luar `.gitignore` `/vendor`) masih menunjuk ke path lama untuk ke-10 kelas. Diverifikasi sebelum: 10 entri `App\Services\<Kelas>` menunjuk path lama; sesudah: 10 entri menunjuk path baru (`App\Services\<Area>\<Kelas>` → `app/Services/<Area>/<Kelas>.php`), "Generated optimized autoload files containing 10520 classes". Tidak mengubah berkas apa pun di repo (vendor/ tidak dikomit).
- Catatan perilaku/risiko: tidak ada perubahan perilaku yang disengaja. Satu insiden proses (bukan perilaku kode) terjadi dan diperbaiki dalam batch ini: commit pertama (Reporting) awalnya ter-`git add` dengan pathspec lama yang sudah tidak ada (`app/Services/ChartDataService.php` dkk., sudah pindah lewat `git mv`), membuat seluruh `git add` gagal (`fatal: pathspec ... did not match any files`) tanpa menjalankan sebagian pun — commit pertama sempat hanya berisi rename murni TANPA perubahan namespace/referensi (0 insertions/deletions). Terdeteksi lewat `git show HEAD:<path>` sebelum lanjut ke area berikutnya, diperbaiki dengan `git commit --amend` (commit ini belum pernah di-push, dibuat dalam sesi yang sama) setelah `git add` ulang dengan path yang benar. Area ke-2 sampai ke-5 tidak mengalami masalah ini (path yang di-`git add` hanya yang benar-benar ada).

### C.2-C Batch 2-C: ubah 6 service dari static menjadi ber-DI

- Smell: Utility/God Static Class — 6 dari 10 service di `app/Services` (setelah 2-B) adalah kelas murni static (bukti: D.1, 40 method static total sebelum batch ini), tidak bisa di-mock lewat container, memaksa seluruh pemanggil (Observer, widget, tes) terikat erat ke implementasi konkret. Bukan perubahan logika; murni mekanisme pemanggilan (static→instance), sesuai keputusan B.5.
- Teknik: Remove Static Modifier — hapus `static` dari deklarasi method, ganti `static::`/`self::` ke `$this->` untuk pemanggilan sesama method dalam kelas yang sama. Urutan: InventoryService → OrderCalculationService → StatsOverviewCalculator → OrderStatsCalculator → ChartDataService → DateRangeService (commit ke-6, lihat temuan di bawah).
- Temuan `DateRangeService` (diperiksa sebelum memutuskan, sesuai instruksi): `getCarbonInstancesFromDateString()` memakai `now()` 3 kali (baris 19, 22, 24 — mem-parsing tanggal "sekarang" saat `$dateString` null atau gagal di-parse). **Hasil: YA memakai waktu sekarang** → dikonversi sebagai commit ke-6 dengan alasan itu.
- Aturan pemanggil yang diterapkan konsisten di seluruh 6 service:
  - `OrderObserver` (model observer): constructor injection (`InventoryService`, `OrderCalculationService`) — container me-resolve `OrderObserver` ulang (tanpa cache) setiap event Eloquent terpicu lewat `Illuminate\Events\Dispatcher::createClassCallable()` → `$this->container->make($class)`, jadi constructor injection tetap berfungsi normal meski Observer bukan singleton.
  - Widget Filament/Livewire (`StatsOverviewWidget`, `OrderStats`, `OrdersChart`, `CustomersChart`): `app(Kelas::class)->method(...)` di dalam method, TIDAK disimpan sebagai properti kelas (properti public Livewire ikut diserialisasi). Untuk `ChartDataService` yang dipanggil 2x dalam satu method (`getOrdersChartData()` lalu `buildChartResponse()`), instance disimpan ke **variabel lokal** di awal method (bukan properti), bukan dua pemanggilan `app()` terpisah — ini gaya yang sama persis dipakai di keempat widget (resolve sekali per invokasi method, bukan per panggilan method service).
  - `app/Helpers/helpers.php` (fungsi global, bukan kelas/Observer/widget) untuk `DateRangeService`: `app(Kelas::class)->method(...)` di dalam masing-masing fungsi, pola yang sama dengan widget.
  - Tes (seluruhnya `extends Tests\TestCase`, memboot aplikasi): `Kelas::method()` → `app(Kelas::class)->method()`. Tidak ada tes unit murni (tanpa boot Laravel) di antara pemanggil 6 kelas ini, sehingga pola `new Kelas()` tidak dipakai di batch ini.
  - Tanpa binding eksplisit di `AppServiceProvider` untuk keenamnya — auto-resolution container cukup (tidak ada interface, constructor sederhana atau tanpa constructor sama sekali untuk 5 dari 6; `OrderObserver` sendiri juga auto-resolved tanpa binding).
- File berubah per commit (lihat `git log --stat` untuk rincian lengkap):
  1. `refactor: ubah InventoryService menjadi service ber-DI` (5 berkas: kelas + `OrderObserver.php` (constructor injection pertama) + 3 berkas tes).
  2. `refactor: ubah OrderCalculationService menjadi service ber-DI` (2 berkas: kelas + `OrderObserver.php` (constructor injection kedua ditambahkan)).
  3. `refactor: ubah StatsOverviewCalculator menjadi service ber-DI` (3 berkas: kelas + `StatsOverviewWidget.php` + `StatsOverviewCalculatorTest.php`).
  4. `refactor: ubah OrderStatsCalculator menjadi service ber-DI` (3 berkas: kelas + `OrderStats.php` + `OrderStatsCalculatorTest.php`).
  5. `refactor: ubah ChartDataService menjadi service ber-DI` (4 berkas: kelas + `OrdersChart.php` + `CustomersChart.php` + `ChartDataServiceTest.php`).
  6. `refactor: ubah DateRangeService menjadi service ber-DI` (2 berkas: kelas + `helpers.php`; tidak ada tes yang memanggil kelas ini secara langsung).
  7. `test: buktikan OrderObserver menerima InventoryService dari container` (1 berkas baru: `tests/Feature/OrderObserverDependencyInjectionTest.php`).
- Tes: 148 lulus (423 assertion) sebelum batch dimulai, tetap 148 lulus setelah commit 1-6, menjadi 149 lulus (424 assertion) setelah commit 7 (1 tes baru). Diverifikasi satu per satu per commit, bukan hanya di akhir.
- Sanity check (tes baru, commit 7): mengubah `->once()` menjadi `->twice()` pada ekspektasi Mockery membuat tes merah seperti diharapkan (`InvalidCountException: ... should be called exactly 2 times but called 1 times`); dikembalikan sebelum commit.
- Bukti angka sebelum → sesudah: method static di `app/Services` **40 → 18** (lihat D.1 untuk rincian per berkas; 18 tersisa = `OrderFormValidator` 7 + `PaymentSettlementService` 7 + `FilamentConfigurationService` 1 + `NotificationBodyBuilder` 3 — keempatnya SENGAJA tidak disentuh batch ini sesuai cakupan). PHPStan 25 error → 25 error (tidak berubah, diverifikasi tiap commit). Jumlah berkas `app/` tetap 85 (tidak ada berkas kelas baru/hilang, hanya isi method yang berubah). Pencarian sisa pemanggilan static (`Kelas::method(`) untuk keenam kelas di seluruh repo di luar `vendor/`: kosong setelah tiap commit (hanya tersisa penyebutan di `docs/LOG-REFACTORING.md`, `docs/REENGINEERING.md` bagian A/B yang sengaja tidak ditulis ulang sebagai rekaman historis, dan `.github/copilot/*.md` yang di luar cakupan instruksi).
- Catatan perilaku/risiko: tidak ada perubahan perilaku yang disengaja. Tidak ada closure `static fn`/`static function` yang memanggil method sesama di keenam kelas ini, sehingga tidak ada kasus yang perlu diubah untuk aturan "closure static tidak boleh `$this`".

## D. Metrik "sebelum reengineering" (hanya angka hasil ukur, Tahap 2-A)

> Angka D.1-D.5 di bawah adalah baseline SEBELUM batch kode produksi apa pun (termasuk sebelum 2-B). Batch 2-B (pemindahan murni, tanpa ubah logika/method) **tidak mengubah** jumlah method static maupun jumlah file per lapisan secara total — hanya lokasi/namespace-nya. D.1.c dan D.3.c di bawah mencatat skrip PERSIS yang dipakai supaya bisa diulang di akhir proyek untuk dibandingkan apple-to-apple.

### D.1 Jumlah method static (per berkas, `grep -cE "^\s*(public|protected|private)?\s*static function"`)

**`app/Services`** (total 40):

| Berkas | Jumlah |
|---|---|
| ChartDataService.php | 4 |
| DateRangeService.php | 2 |
| FilamentConfigurationService.php | 1 |
| InventoryService.php | 7 |
| NotificationBodyBuilder.php | 3 |
| OrderCalculationService.php | 2 |
| OrderFormValidator.php | 7 |
| OrderStatsCalculator.php | 2 |
| PaymentSettlementService.php | 7 |
| StatsOverviewCalculator.php | 5 |

**`app/Filament`** (total 169, hanya berkas dengan method static > 0, 21 berkas): tertinggi `ProductForm.php` dan `ProductInfolist.php` (18), `UserResource.php` (17), `OrderResource.php` (15), `CategoryResource.php` (12). Rincian lengkap di riwayat perintah; tidak diulang di sini karena bukan fokus Tahap 2-A.

Koreksi: Tahap 1 tidak menyebutkan total angka ini secara eksplisit tervalidasi; angka 40 (Services) dan 169 (Filament) adalah hasil hitung pertama yang diverifikasi dengan skrip di atas.

#### D.1.e `app/Services` SETELAH Tahap 2-C (skrip D.1.c dijalankan ulang persis)

| Berkas | Sebelum 2-C | Sesudah 2-C |
|---|---|---|
| `Inventory/InventoryService.php` | 7 | **0** (ber-DI) |
| `Orders/OrderCalculationService.php` | 2 | **0** (ber-DI) |
| `Orders/OrderFormValidator.php` | 7 | 7 (di luar cakupan 2-C) |
| `Payments/PaymentSettlementService.php` | 7 | 7 (di luar cakupan 2-C) |
| `Reporting/ChartDataService.php` | 4 | **0** (ber-DI) |
| `Reporting/DateRangeService.php` | 2 | **0** (ber-DI) |
| `Reporting/OrderStatsCalculator.php` | 2 | **0** (ber-DI) |
| `Reporting/StatsOverviewCalculator.php` | 5 | **0** (ber-DI) |
| `Support/FilamentConfigurationService.php` | 1 | 1 (tetap static, keputusan B.5) |
| `Support/NotificationBodyBuilder.php` | 3 | 3 (tetap static, keputusan B.5) |
| **Total `app/Services`** | **40** | **18** |

`app/Filament` total method static: tetap **169** (tidak disentuh batch ini — pemanggil widget/resource hanya berubah cara memanggil service, bukan kehilangan/menambah method static miliknya sendiri).

#### D.1.c Skrip persis (untuk diulang di akhir proyek)

```bash
# Per berkas:
for f in app/Services/*.php; do   # setelah 2-B: for f in $(find app/Services -name '*.php');
  n=$(grep -cE "^\s*(public|protected|private)?\s*static function" "$f")
  echo "$n  $f"
done

# Total:
grep -rE "^\s*(public|protected|private)?\s*static function" app/Services/*.php | wc -l   # setelah 2-B: $(find app/Services -name '*.php')
find app/Filament -name "*.php" -exec grep -E "^\s*(public|protected|private)?\s*static function" {} \; | wc -l
```

### D.2 Jumlah tes

**146 lulus, 415 assertion** (`php artisan test`, dijalankan ulang pada commit `17c8a11`, sebelum penambahan tes Tahap 2-A).

### D.3 Jumlah berkas per lapisan (`find <folder> -name '*.php' | wc -l`, total 85, cocok dengan Tahap 1)

| Lapisan | Jumlah |
|---|---|
| Services | 10 |
| Models | 7 |
| Policies | 5 |
| Enums | 3 |
| DTOs | 1 |
| Observers | 1 |
| Casts | 1 |
| Helpers | 2 |
| Filament/Resources (termasuk Pages/Components/Widgets di dalamnya) | 33 |
| Filament/Widgets (top-level) | 4 |
| Filament/Pages (top-level) | 4 |
| Filament/Clusters | 3 |
| Filament/Imports + Exports | 4 |
| Filament/Providers | 1 |
| Livewire | 3 |
| Http | 2 |
| Providers (root) | 1 |
| **Total `app/`** | **85** |

#### D.3.c Skrip persis (untuk diulang di akhir proyek)

```bash
find app/Services -name '*.php' | wc -l
find app/Models -name '*.php' | wc -l
find app/Policies -name '*.php' | wc -l
find app/Enums -name '*.php' | wc -l
find app/DTOs -name '*.php' | wc -l
find app/Observers -name '*.php' | wc -l
find app/Casts -name '*.php' | wc -l
find app/Helpers -name '*.php' | wc -l
find app/Filament/Resources -name '*.php' | wc -l
find app/Filament/Widgets -name '*.php' | wc -l
find app/Filament/Pages -name '*.php' | wc -l
find app/Filament/Clusters -name '*.php' | wc -l
find app/Filament/Imports app/Filament/Exports -name '*.php' | wc -l
find app/Providers/Filament -name '*.php' | wc -l
find app/Livewire -name '*.php' | wc -l
find app/Http -name '*.php' | wc -l
find app/Providers -maxdepth 1 -name '*.php' | wc -l
find app -name '*.php' | wc -l   # total, harus sama dengan jumlah semua baris di atas
```

Catatan setelah 2-B: baris pertama (`app/Services`) kini menghitung rekursif ke 5 subfolder (`find` tanpa `-maxdepth 1` sudah otomatis rekursif) — jumlahnya tetap 10, hanya lokasinya berpindah (lihat D.3.d).

#### D.3.d Struktur `app/Services` setelah batch 2-B (untuk referensi, bukan baseline "sebelum")

```
app/Services/Inventory/InventoryService.php
app/Services/Orders/OrderCalculationService.php
app/Services/Orders/OrderFormValidator.php
app/Services/Payments/PaymentSettlementService.php
app/Services/Reporting/ChartDataService.php
app/Services/Reporting/DateRangeService.php
app/Services/Reporting/OrderStatsCalculator.php
app/Services/Reporting/StatsOverviewCalculator.php
app/Services/Support/FilamentConfigurationService.php
app/Services/Support/NotificationBodyBuilder.php
```

### D.4 Duplikat data `order_item` (SELECT read-only, `php artisan tinker`)

```
SELECT order_id, product_id, COUNT(*) AS c FROM order_item GROUP BY order_id, product_id HAVING c > 1
```

Hasil: **0 baris duplikat** dari total **181 baris** di tabel `order_item` (database lokal saat ini). Tidak ada test yang membuat dua `OrderItem` dengan `order_id`+`product_id` sama pada order yang sama (diverifikasi lewat pencarian `items()->create(` di seluruh `tests/`).

### D.5 PHPStan level 8

**25 error** (`vendor/bin/phpstan analyse -c phpstan.neon --no-progress --error-format=json`, exit code 1). Keluaran JSON lengkap disimpan di `%TEMP%\phpstan-sebelum.json` (di luar repo, tidak dikomit). Kategori terbesar: `staticClassAccess.privateMethod` (7, dari `OrderForm.php` dan `PaymentSettlementService.php` — diperbaiki dengan `self::`/`$this->`, **bukan** dengan DI, sesuai koreksi Tahap 2-A butir (b)).

**Setelah Tahap 2-C**: tetap **25 error** (`vendor/bin/phpstan analyse -c phpstan.neon --no-progress`, dijalankan ulang setelah commit terakhir konversi DI). Tidak berkurang karena 7 dari 7 error `staticClassAccess.privateMethod` berasal dari `OrderForm.php` (4, bukan service) dan `PaymentSettlementService.php` (3, service yang SENGAJA tidak disentuh batch ini) — bukan dari salah satu dari 6 service yang dikonversi. Tidak bertambah karena konversi static→instance tidak memperkenalkan tipe baru yang tidak dikenal PHPStan (constructor injection dan `app(Kelas::class)` keduanya type-safe).

### D.6 Lizard / PhpMetrics / jscpd

Belum dijalankan — di luar cakupan Tahap 2-A (hanya `docs/` dan `tests/`). Perintah siap dipakai saat batch kode produksi dimulai: `lizard app -l php`, `phpmetrics --report-html=<dir> app`, `npx jscpd app --reporters console,json --output <dir>` (parameter harus sama dengan baseline lama).
