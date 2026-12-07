# Reengineering cafe-pos — Tahap 1, 2-A, 2-B, 2-C, 2-D, 2-E, 2-F, 2-G, 2-H, 2-I, 2-J

Branch kerja: `reengineering-epl`. Titik awal: commit `17c8a11`. Tahap 1 dan 2-A tidak mengubah `app/`, `database/`, `routes/`, `config/`, `resources/` — hanya menambah `docs/` dan `tests/`. Tahap 2-B adalah batch kode produksi PERTAMA: memindahkan 10 kelas `app/Services` yang sebelumnya datar ke lima area (`Reporting`, `Orders`, `Inventory`, `Payments`, `Support`) — HANYA pemindahan berkas + namespace + referensi, tanpa perubahan logika, nama method, atau static→instance. Tahap 2-C mengubah 6 dari 10 service (lihat C.2-C) dari static menjadi ber-instance (DI) — HANYA hapus `static`, ganti `static::`/`self::` ke `$this->`, dan ubah cara pemanggil me-resolve instance; tidak ada perubahan logika, nama method, visibilitas, parameter, atau nilai kembalian. Tahap 2-D (lihat C.2-D) mengubah `PaymentSettlementService` ke DI, memperbaiki eager-load N+1 di aksi cetak PDF, menghapus relasi warisan `Order::payment()`, dan memisahkan penyesuaian stok ke event `OrderStatusChanged` + listener. Tahap 2-E (lihat C.2-E) mengubah `OrderFormValidator` ke DI (service ber-DI terakhir, kecuali `NotificationBodyBuilder`/`FilamentConfigurationService` yang tetap static per keputusan B.5), menerapkan aturan sanitasi referensi `PaymentSettlementService` ke jalur tulis Repeater pembayaran (perubahan perilaku disengaja), mengevaluasi (tanpa mengerjakan) constraint unik `order_item`, dan memperbaiki 2 kategori PHPStan tanpa risiko perilaku. Tahap 2-F (lihat C.2-F) mengarakterisasi celah overselling lewat dua baris repeater produk sama (TIDAK diperbaiki), mengoreksi bug transkripsi di D.1.g, melengkapi temuan dan "Pekerjaan lanjutan dan keterbatasan", serta memperbarui README.md. **Tahap 2-G** (lihat C.2-G) MEMPERBAIKI celah overselling (OrderFormValidator menjumlahkan qty per produk), menambah aturan bisnis baru "satu produk sekali per pesanan" (Filament `->distinct()`, perubahan perilaku disengaja), menambah migrasi `unique(order_id, product_id)` pada `order_item`, dan memperbaiki PHPStan dari 12 sisa (lanjutan 2-E) menjadi 1. Referensi class di bagian A dan diagram Mermaid di bawah ini mencerminkan namespace/gaya panggilan/arsitektur SAAT ditulis (Tahap 1/2-A, sebelum 2-B/2-C/2-D/2-E/2-F/2-G) dan sengaja tidak ditulis ulang agar tetap jadi rekaman historis yang akurat; struktur dan gaya panggilan terkini ada di bagian C dan D.

## A. Reverse engineering

> Seluruh bagian A ini (A.1-A.4) adalah SNAPSHOT reverse engineering pada commit `17c8a11` (titik awal branch `reengineering-epl`, Tahap 1), BUKAN kondisi kode sekarang. Empat batch kode produksi sesudahnya (2-B, 2-C, 2-D — lihat bagian C) sudah mengubah namespace, cara pemanggilan service, dan arsitektur stok/pembayaran yang digambarkan di sini. Gunakan bagian C dan D untuk kondisi terkini.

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

> Diputuskan pada Tahap 2-B, dicatat apa adanya (bukan hasil analisis ulang Claude — ini keputusan pengguna). Status eksekusi diperbarui per batch.

1. **Pembayaran**: jalur tulis akan memakai aturan `PaymentSettlementService` (sanitasi referensi + jumlah > 0). **SELESAI pada Tahap 2-E** (lihat C.2-E): referensi disanitasi lewat `mutateRelationshipDataBeforeCreateUsing`/`BeforeSaveUsing` pada `OrderPaymentsRepeater`; jumlah > 0 DITEMUKAN sudah ada sejak sebelumnya lewat `->minValue(1)`. Tanpa UI sisa/kembalian baru. Pembayaran melebihi tagihan tetap diizinkan.
2. **`Order::payment()` (hasOne)**: **SELESAI pada Tahap 2-D** — eager-load diperbaiki ke `'payments'`, relasi `payment()` dihapus dari `Order.php` setelah terbukti `tests/Feature/MultiPaymentTest.php` hanya menguji kompatibilitas mundur.
3. **`InventoryService::adjustForOrderItemChanges()`**: dipertahankan (tidak dihapus) — keputusan tetap berlaku, tidak ada perubahan di Tahap 2-E.
4. **Constraint unik `order_item(order_id, product_id)`**: **DIEVALUASI pada Tahap 2-E (hasil saat itu: TIDAK DIKERJAKAN, karena form membolehkan duplikat), DIBALIK pada Tahap 2-G setelah butir 8 di bawah membuat form MENOLAK duplikat** — migrasi `2026_02_25_000000_add_unique_constraint_to_order_item_table.php` **DIBUAT** (lihat C.2-G). Data lokal tetap 0 duplikat; migrasi memeriksa ulang sebelum menambah index dan akan berhenti dengan `RuntimeException` (tanpa mengubah data) bila ternyata ada duplikat di database tempat migrasi dijalankan. **Pemakai wajib menjalankan `php artisan migrate` sendiri** — belum dijalankan pada database lokal oleh asisten.
5. **DI (dependency injection)**: `InventoryService`, `OrderCalculationService`, `PaymentSettlementService`, `StatsOverviewCalculator`, `OrderStatsCalculator`, `ChartDataService` — **SELESAI** (2-C dan 2-D). `OrderFormValidator` — **SELESAI pada Tahap 2-E**. Tetap static: `NotificationBodyBuilder`, `FilamentConfigurationService` (tidak ada rencana mengubah). `DateRangeService` — **SELESAI** (2-C, terbukti memakai `now()`).
6. **Perubahan stok**: **SELESAI pada Tahap 2-D** — event `OrderStatusChanged` + listener sinkron `AdjustStockOnOrderStatusChange`.
7. **Di luar cakupan**: upgrade Filament 5.12 ditunda (lihat C.2-F "Pekerjaan lanjutan dan keterbatasan", belum berubah di 2-G). `StatsOverviewCalculator.php:60` (`method.notFound` PHPStan) **DIPERBAIKI pada Tahap 2-G** (lihat C.2-G) dengan memisahkan method per cabang tabel, bukan dengan ignore — statusnya sebagai false positif tetap benar, tapi kini diselesaikan di level kode, bukan dibiarkan.
8. **Satu produk hanya boleh muncul sekali per pesanan**: **BARU, SELESAI pada Tahap 2-G** (lihat C.2-G) — **PERUBAHAN PERILAKU DISENGAJA**. Dipicu oleh temuan celah overselling (dua baris produk sama yang masing-masing dalam batas stok tapi totalnya melebihi). Dua bagian: (a) `OrderFormValidator::hasSufficientStock()` diperbaiki agar menjumlahkan qty per `product_id` sebelum membandingkan ke stok (menutup overselling itu sendiri, berlaku untuk SEMUA kasus termasuk yang lolos lewat constraint butir 4 di atas bila constraint belum aktif); (b) `OrderItemsRepeater::getProductIdField()` memakai Filament `->distinct()` (aturan baru: tak boleh ada dua baris produk sama sama sekali, terlepas dari stok cukup atau tidak).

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

### C.2-D Batch 2-D: PaymentSettlementService ber-DI, fix N+1 nota, hapus relasi warisan, event stok

- Commit 1 (`test:`) — karakterisasi `DateRangeService` dengan `Carbon::setTestNow()`: 3 kasus (dateString null, string valid, string gagal parse). Temuan: input yang gagal total parse melempar `Carbon\Exceptions\InvalidFormatException`, BUKAN mengembalikan null — sehingga fallback `!== null` di kode (baris 21-24) tidak pernah tercapai lewat jalur ini. Dicatat, tidak diperbaiki.
- Commit 2 (`refactor:`) — `PaymentSettlementService` ke DI. Investigasi dulu: aksi cetak (`OrderTable::getPdfAction()`) memakai `Blade::render('invoice', [...])`, tes nota memakai `view('invoice', [...])->render()`; diverifikasi lewat `Illuminate\View\Component::extractBladeViewFromString()` bahwa `Blade::render()` mendeteksi nama view yang sudah ada dan mendelegasikan ke resolusi view normal — keduanya merender berkas Blade yang sama. **Pilihan (B) `@inject` di Blade**, bukan (A) method pembangun data: (A) akan memaksa aksi cetak dan 3 berkas tes nota mengubah cara memanggil `view()`; (B) hanya menyentuh `resources/views/invoice.blade.php`, nol perubahan di `OrderTable.php` dan nol perubahan assertion tes nota. PHPStan turun 25 → 22 (3 error `staticClassAccess.privateMethod` milik kelas ini hilang alami lewat `$this->`).
- Commit 3 (`fix:`) — eager-load `OrderTable.php:163` dari `'payment'` (hasOne, salah target) ke `'payments'` (hasMany, yang benar-benar dibaca `invoice.blade.php`), menutup N+1. Tes baru mengambil closure aksi lewat `Action::getActionFunction()` (method publik Filament) dan memanggilnya manual tanpa mengirim `StreamedResponse`-nya, agar `$record->load(...)` tereksekusi tanpa memicu render Blade/dompdf yang berat. Perubahan performa, bukan fungsional.
- Commit 4 (`refactor:`) — hapus `Order::payment()` (hasOne warisan). Pencarian ulang lengkap (`->payment\b`, `'payment'`, `"payment`, `payment\.`, `->payment(`) di `app/`, `resources/`, `database/`, `routes/`, `tests/`, `config/` di luar `vendor/`: satu-satunya pemakaian nyata tersisa adalah `tests/Feature/MultiPaymentTest.php` (`test_backward_compatibility_with_existing_single_payment`, assertion `$order->payment->id`). Tes TIDAK dihapus — hanya assertion itu yang dihapus; 2 assertion `payments()` yang sudah ada dipertahankan.
- Commit 5 (`test:`) — karakterisasi "pesanan dibuat langsung dengan status yang mengonsumsi stok", ditambahkan SEBELUM commit refactor event (sesuai instruksi) karena belum ada tes untuk kasus ini. Temuan (diverifikasi tinker): item tidak mungkin ada pada saat `Order` baru pertama kali tersimpan (butuh `order_id` yang baru terbit), dan save() yang dipicu `touch()` dari item yang ditambahkan setelahnya TIDAK lagi `isDirty('status')` — jadi stok TIDAK berkurang sama sekali untuk skenario ini. Dipin apa adanya.
- Commit 6 (`refactor:`) — pisahkan penyesuaian stok ke `App\Events\OrderStatusChanged` (Order, status lama, status baru) + `App\Listeners\AdjustStockOnOrderStatusChange` (sinkron, tanpa `ShouldQueue`). `OrderObserver::saved()` memicu event pada kondisi PERSIS sama dengan `InventoryService::adjustForOrderSaved()` lama (`isDirty('status')`); logika derivasi status lama/baru dipindah apa adanya ke Observer. `InventoryService::handleStatusChange()` diubah visibility protected→public (satu-satunya perubahan pada kelas ini); `adjustForOrderSaved()` yang jadi orphan dihapus. `OrderObserver` tidak lagi bergantung pada `InventoryService`. Tidak ada `EventServiceProvider` di app ini — murni auto-discovery Laravel; diverifikasi `php artisan event:list` menunjukkan `OrderStatusChanged` dengan **tepat satu** listener (`AdjustStockOnOrderStatusChange@handle`). Tes DI dari commit `ec5fe0d` (2-C) diperbarui dengan sengaja (kini membuktikan LISTENER, bukan Observer, menerima `InventoryService` dari container); tes baru `OrderStatusChangedEventTest` (`Event::fake`) membuktikan event terpicu tepat sekali saat status berubah dan tidak terpicu saat save tanpa perubahan status.
- Commit 7 (`docs:`) — pembaruan dokumen ini.
- Tes: 152 lulus sebelum batch (sesudah 2-C) → 157 lulus (442 assertion) setelah commit 6, sebelum docs. Diverifikasi satu per satu per commit, tidak ada yang gagal/dilemahkan.
- PHPStan: 25 (sebelum 2-D) → 22 (sesudah commit 2) → tetap 22 di commit 3-6 (lihat D.5).
- Bukti angka sebelum → sesudah: jumlah berkas `app/Services` tetap 10 (lihat D.3), method static `PaymentSettlementService.php` 7 → 0 (lihat D.1.f). Jumlah berkas `app/` 85 → 87 (+`app/Events/OrderStatusChanged.php`, +`app/Listeners/AdjustStockOnOrderStatusChange.php`).
- Catatan perilaku/risiko: satu perubahan performa disengaja (eager-load N+1, commit 3) dan satu perubahan struktural pada tes warisan (assertion `$order->payment->id` dihapus, commit 4) — keduanya dicatat eksplisit di pesan commit masing-masing, bukan "diperbaiki diam-diam". Tidak ada perubahan perilaku stok/pembayaran yang disengaja lainnya.

### C.2-E Batch 2-E: OrderFormValidator ber-DI, aturan pembayaran, evaluasi constraint, PHPStan

- Commit 1 (`refactor:`) — `OrderFormValidator` ke DI (service ber-DI terakhir dari daftar B.5). Hapus `static` dari ke-7 method, `static::` → `$this->`. Pemanggil `OrderItemsRepeater::validateItemsRepeater()`/`validateInventoryAvailability()` (keduanya tetap `protected static`, dipanggil dari closure Filament `static function`) memakai `app(OrderFormValidator::class)` lewat variabel lokal — tidak ada `$this` yang masuk ke closure static, tidak ada properti public. Tes (memboot aplikasi) diganti `app(OrderFormValidator::class)->method()`.
- Commit 2 (`feat:`, **PERUBAHAN PERILAKU DISENGAJA**) — jalur tulis pembayaran lewat `OrderPaymentsRepeater` memakai aturan `PaymentSettlementService`. Aturan yang dibaca dulu: `addPayment()` menolak `amount <= 0` dan `amount > PHP_INT_MAX/10000`; `sanitizeReference()` mengganti run 13-19 digit dengan `'****'` (pola PAN), run 3-4 digit berdiri sendiri dengan `'***'` (pola CVV), lalu potong ke 191 karakter. Diterapkan TERBATAS: (a) sanitasi referensi lewat `mutateRelationshipDataBeforeCreateUsing`/`BeforeSaveUsing` yang memanggil ulang `PaymentSettlementService::sanitizeReference()` (dibuka jadi `public`, satu-satunya perubahan pada service ini); (b) jumlah > 0 **DITEMUKAN SUDAH ADA** sejak sebelum batch ini lewat `->minValue(1)`/`->required()` pada `getAmountField()` — tidak ada kode baru untuk bagian ini, hanya tes karakterisasi. Tanpa UI sisa/kembalian baru, tanpa penolakan pembayaran melebihi tagihan, **TANPA migrasi data** (baris `payments` lama dengan referensi mentah TIDAK dimasking ulang). Tes ke-2 `OrderPaymentsRepeaterPersistenceTest` ("stores reference raw...") diubah DENGAN SENGAJA menjadi "masks reference..." (assertion kini `'****'`, bukan nilai mentah); tes ke-1 tidak diubah. Dua tes baru untuk jumlah 0 dan negatif lewat form (keduanya membuktikan validasi yang SUDAH ADA, bukan baru).
- Commit 3 (`test:`) — karakterisasi dua baris repeater produk sama lewat `CreateOrder` (Livewire), mensimulasikan payload `data.items` yang memuat produk sama dua kali (jalur UI normal tidak bisa membuat ini karena repeater dibangun satu baris per produk dari katalog). **Hasil yang teramati**: TIDAK ADA validasi yang menolak, TIDAK ADA penggabungan — order tersimpan dengan DUA baris `order_item` terpisah untuk `product_id` yang sama (qty 2 dan 3, bukan digabung jadi qty 5). Kode tidak diubah.
- Pemeriksaan data lokal (ulang, read-only via tinker): `SELECT order_id, product_id, COUNT(*) FROM order_item GROUP BY order_id, product_id HAVING COUNT(*) > 1` → **0 duplikat** dari 185 baris (naik dari 181 di Tahap 2-A karena tes-tes baru yang membuat order/item).
- **Keputusan constraint unik** (berdasarkan commit 3 + pemeriksaan data di atas): form MEMBOLEHKAN dua baris produk sama → sesuai aturan keputusan B.4 sendiri, **constraint TIDAK dibuat**. Tidak ada migrasi. Opsi untuk masa depan (dicatat, tidak dikerjakan): (i) tambah validasi form (tolak produk duplikat di `OrderFormValidator`/`OrderItemsRepeater`) DULU, baru constraint DB sebagai pengaman lapis kedua — ini mengubah perilaku (pesanan dua-baris-produk-sama yang sebelumnya diterima akan mulai ditolak); atau (ii) biarkan form apa adanya dan terima bahwa DB tidak menjamin keunikan — status quo, tanpa perubahan perilaku.
- Commit 4a (`refactor:`) — PHPStan `staticClassAccess.privateMethod`, 4 sisa di `OrderForm.php`: `static::` → `self::` pada 4 pemanggilan method private sesama kelas. Tanpa risiko (tidak ada subclass `OrderForm`). PHPStan 22 → 18.
- Commit 4b (`refactor:`) — PHPStan `return.type` pada Builder generik, 6 error: anotasi PHPDoc inline `@var` yang menegaskan tipe generik yang benar (`OrderResource` x2, `ProductResource`, `UserResource`: `parent::...()` dari Filament Resource dasar mengembalikan `Builder<Model>` bukan `Builder<model spesifik>`; `OrderFormValidator::filterItemsWithQuantity()`: resolusi generik `Collection` yang berbeda secara internal meski tercetak identik; `StatsOverviewCalculator::buildPeriodQuery()`: union type yang ikut menyertakan `Customer` polos). TANPA mengubah query apa pun. PHPStan 18 → 12.
- Commit 5 (`docs:`) — pembaruan dokumen ini.
- Tes: 160 lulus (463 assertion) setelah commit 1-4b (tidak berubah lagi sejak commit 3, karena commit 4a/4b murni PHPStan tanpa tes baru).
- PHPStan: 22 (sebelum 2-E) → 18 (commit 4a) → 12 (commit 4b).
- Bukti angka sebelum → sesudah: method static `app/Services` **18 → 11** (hanya `OrderFormValidator` 7→0); `app/Filament` method static **169 → 170** (+1, method baru `OrderPaymentsRepeater::sanitizeReferenceInData()` dari commit 2 — bukan pengurangan dari service manapun). Jumlah berkas `app/` tetap **87** (tidak ada berkas baru/hilang di batch ini, hanya isi method).
- Catatan perilaku/risiko: satu perubahan perilaku disengaja (commit 2, sanitasi referensi pembayaran). Tidak ada migrasi apa pun yang dijalankan (`php artisan migrate`/`migrate:fresh` TIDAK dipanggil sepanjang batch ini, sesuai instruksi).

#### Tabel: Error PHPStan tersisa dan alasannya (12, setelah Tahap 2-E)

| Kategori | Jumlah | Alasan tidak diperbaiki |
|---|---|---|
| `method.deprecated` | 5 | Terkait API Filament versi yang sedang ditahan (`lazy()`→`live(onBlur: true)`, `getRawItemState()`→`getItemStateSnapshot()`, `schema()`→`form()` pada `BaseFilter`) — memperbaikinya berarti mengikuti jalur migrasi Filament yang lebih luas, di luar cakupan batch PHPStan murni. |
| `property.nonObject` | 4 | `OrderResource.php:142`, `ProductResource.php:104`, `OrderStatsCalculator.php:33,35` — menambah `?->` akan MENGUBAH PERILAKU pada kasus relasi benar-benar null (silent-null vs error saat ini), bukan perbaikan tipe murni. |
| `argument.type` | 1 | `ListProducts.php:43` — perlu pemeriksaan lebih dalam ke pola pemanggilan `Table::query()`; berpotensi mengubah query, di luar cakupan "tanpa risiko perilaku runtime" batch ini. |
| `nullsafe.neverNull` | 1 | `InventoryService.php:110` — PHPStan bilang `$order->status` tak pernah null sehingga `?->` tak perlu, TAPI ini belum dibuktikan benar untuk SEMUA kasus runtime (termasuk Order baru yang belum disimpan, di mana `status` punya default di migrasi tapi belum tentu di-hydrate di memori sebelum `save()` pertama) — tanpa pembuktian itu, dibiarkan apa adanya sesuai instruksi. |
| `method.notFound` | 1 | `StatsOverviewCalculator.php:60` — false positive yang sudah diverifikasi Tahap 2-A (`notCancelled()` hanya dipanggil pada cabang `$table === TABLE_ORDERS`, terbukti lewat test yang lulus tanpa exception untuk cabang Customer). Tidak diperbaiki, TANPA `@phpstan-ignore`. |
| **Total** | **12** | |

### C.2-F Batch 2-F: karakterisasi overselling, koreksi dokumen, README

- Commit 1 (`test:`) — karakterisasi overselling lewat dua baris repeater produk sama (stok 10, qty 6+6). **Hasil yang teramati**: form TIDAK menolak, order tersimpan 2 baris `order_item` (total qty 12), dan saat status dipindah ke Processing, `stock_quantity` produk menjadi **NEGATIF (10 → -2)** — overselling nyata terjadi. TIDAK diperbaiki. Sebab (`app/Services/Orders/OrderFormValidator.php:80-91`, `hasSufficientStock()`): method membandingkan qty TIAP BARIS satu per satu terhadap stok yang sama dalam satu `foreach`, tanpa menjumlahkan qty per `product_id` dulu; `fetchStockLevels()` (baris 69-74) mengambil stok sekali lewat `pluck('stock_quantity','id')` dan nilai itu tidak dikurangi antar iterasi, sehingga baris kedua tidak "melihat" baris pertama sudah memakai sebagian stok yang sama.
- Commit ini (`docs:`) — koreksi tabel D.1.g (bug transkripsi Total, lihat catatan di D.1.g) dan pelengkapan temuan di bawah.

#### Temuan tambahan (dikonsolidasikan, Tahap 2-F)

1. **Efek samping aturan masking `sanitizeReference()`** (`app/Services/Payments/PaymentSettlementService.php:124-135`, diterapkan ke Repeater sejak commit `5e2fa78`): regex kedua (`/\b\d{3,4}\b/` → `'***'`) menyamarkan SETIAP angka 3-4 digit yang berdiri sendiri (word boundary), bukan hanya kode CVV. Referensi pembayaran berisi nomor non-sensitif seperti "INV-2024-456" atau "Order #123" ikut tersamarkan menjadi "INV-2024-***"/"Order #***" — efek samping yang melekat pada aturan service aslinya (bukan bug baru dari penerapan di Repeater), belum pernah dipisah antara "kode rahasia pendek" vs "nomor referensi/invoice pendek".
2. **Validasi jumlah > 0 sudah ada SEBELUM Tahap 2-E**: `OrderPaymentsRepeater::getAmountField()` (`->minValue(1)`/`->required()`) sudah menolak amount ≤ 0 sejak sebelum commit `5e2fa78`, diverifikasi empiris (lihat C.2-E). Jadi **satu-satunya perubahan perilaku nyata** di commit `5e2fa78` adalah masking referensi (butir 1 di atas) — bagian "jumlah > 0" pada pesan commit itu hanya menambah tes karakterisasi, bukan kode baru.
3. **`DateRangeService::getCarbonInstancesFromDateString()` melempar exception pada string tanggal tak valid, BUKAN fallback ke `now()`** (`app/Services/Reporting/DateRangeService.php:21-24`, diverifikasi Tahap 2-D lewat tinker): `Carbon::createFromFormat()` yang gagal total mem-parse melempar `Carbon\Exceptions\InvalidFormatException`; pengecekan `!== null` di kode untuk fallback ke `now()` tidak pernah tercapai lewat jalur input yang benar-benar tak bisa diparse (hanya tercapai untuk kasus yang secara struktural valid tapi overflow numerik, mis. "32/13/2026", yang di-"maafkan" Carbon dengan overflow tanggal, bukan null).
4. **Hasil karakterisasi overselling** (butir 1 di atas): dua baris repeater produk sama bisa membuat stok negatif; `OrderFormValidator` tidak menjumlahkan qty per produk sebelum membandingkan ke stok.
5. **Keputusan constraint unik `order_item(order_id, product_id)`**: TIDAK DIKERJAKAN (Tahap 2-E) karena form membolehkan baris produk duplikat — bukti tambahan dari butir 1/4: bukan hanya soal keunikan baris, tapi *constraint unik saja tidak akan mencegah overselling* (constraint mencegah DUA BARIS dengan `product_id` sama, tapi masalah intinya adalah validasi stok yang tidak menjumlahkan, bukan soal baris ganda itu sendiri — menambah constraint TANPA memperbaiki `hasSufficientStock()` dulu tidak menutup celah overselling, hanya memindahkannya dari "dua baris" ke "satu baris qty besar" yang validasinya SAMA TIDAK BENAR untuk kasus lain, mis. edit berulang). Opsi lanjutan tetap seperti tercatat di Tahap 2-E: (i) perbaiki `hasSufficientStock()` agar menjumlahkan qty per `product_id` DULU sebelum membandingkan ke stok (menutup celah overselling, perubahan perilaku: pesanan yang sebelumnya lolos karena tidak teragregasi akan mulai ditolak), opsional diikuti constraint DB sebagai pengaman lapis kedua; atau (ii) status quo, tanpa perubahan perilaku, celah overselling tetap ada.

#### Pekerjaan lanjutan dan keterbatasan (Tahap 2-F)

- **Filament 5.12 ditahan**: `composer.json` mengunci `filament/filament: ~5.11.0`. Diverifikasi lewat `composer audit` (read-only, tidak menjalankan update/require): **18 advisory keamanan** pada 7 paket (`filament/filament`, `filament/schemas`, `filament/support`, `filament/tables`, dll., rentang terdampak `>=5.0.0,<5.12.1`) — judul yang muncul antara lain "Mounted action authorization can be bypassed" dan "Hidden pivot attributes may be exposed in relationship UI state". Selain itu, menurut informasi yang diberikan pengguna (belum diverifikasi independen oleh asisten lewat upgrade sungguhan, karena upgrade di luar cakupan dan dilarang tanpa izin eksplisit): Filament 5.12 membawa regresi yang menyebabkan baris `order_item` duplikat saat mengedit repeater. Upgrade butuh keputusan terpisah (menimbang 18 advisory vs risiko regresi repeater), di luar cakupan batch reengineering ini.
- **12 error PHPStan tersisa**: lihat tabel "Error PHPStan tersisa dan alasannya" di C.2-E — `method.deprecated` (5, terkait versi Filament yang ditahan di atas), `property.nonObject` (4, memperbaikinya mengubah perilaku kasus null), `argument.type` (1), `nullsafe.neverNull` (1, belum dibuktikan benar untuk semua kasus runtime), `method.notFound` (1, false positive terverifikasi).
- **Nota (invoice) masih memakai `@inject`**: `resources/views/invoice.blade.php` menyuntik `PaymentSettlementService` langsung ke view (`@inject('paymentSettlementService', ...)`, Tahap 2-D). View "tahu" tentang service aplikasi — bukan pelanggaran arsitektur yang gawat untuk sebuah Blade partial nota PDF, tapi tetap meninggalkan logika kalkulasi (paid/change amount) di lapisan presentasi, bukan di-precompute oleh pemanggil (`OrderTable::getPdfAction()`). Opsi (A) dari Tahap 2-D (method pembangun data `invoiceViewData()`) tetap menjadi alternatif yang belum dikerjakan, dengan trade-off yang sama seperti dianalisis saat itu (memperluas area perubahan ke aksi cetak dan 3 berkas tes nota).
- **Celah overselling** (temuan butir 1/4/5 di atas): dicatat, tidak diperbaiki.

> **Diperbarui Tahap 2-G**: butir "celah overselling" dan "12 error PHPStan tersisa" di atas SUDAH DIPERBAIKI — lihat C.2-G dan tabel PHPStan akhir di bawah. Dua butir lain ("Filament 5.12 ditahan", "Nota masih memakai @inject") TIDAK disentuh di Tahap 2-G, tetap berlaku seperti tercatat.
>
> **Diperbarui Tahap 2-I**: butir "Nota (invoice) masih memakai `@inject`" di atas SUDAH DIPERBAIKI — lihat C.2-I. Satu-satunya butir yang masih berlaku dari daftar ini adalah "Filament 5.12 ditahan".

### C.2-G Batch 2-G: tutup overselling, aturan satu produk sekali, constraint DB, PHPStan ke 1 sisa

- **Butir 0 (analisis, tanpa commit)**: dibaca `OrderItemsRepeater.php` — `addable(false)` (baris 78) dan `deletable(false)` (baris 79) mengunci jumlah baris; `product_id` adalah `Hidden::make('product_id')` (baris 139), bukan `Select`, sehingga `disableOptionsWhenSelectedInSiblingRepeaterItems()` tidak ditemukan dan tidak relevan; `formatItemsState()`/`buildProductQuery()` (baris 238-266) membangun satu baris per produk dari katalog secara otomatis. **Simpulan**: dua baris produk sama TIDAK BISA dibuat lewat UI biasa, hanya lewat state Livewire yang dimanipulasi langsung (`->set('data.items', ...)`, seperti yang dipakai tes karakterisasi sejak Tahap 2-F).
- Commit 1 (`fix:`) — `OrderFormValidator::hasSufficientStock()` (`app/Services/Orders/OrderFormValidator.php`) diperbaiki: tambah `sumQuantityByProduct()` yang mengelompokkan item per `product_id` dan menjumlahkan qty SEBELUM dibandingkan ke `stockLevels`. Untuk kasus tanpa duplikat, hasil agregasi = qty baris itu sendiri — 9 tes `OrderFormValidatorTest` lama LULUS TANPA DIUBAH. Tes karakterisasi overselling (`OrderItemsDuplicateProductOversellingTest`, Tahap 2-F commit `4bbf4a8`) DIUBAH DENGAN SENGAJA: dulu memin "stok jadi negatif", kini memin "ditolak validasi, order tidak tersimpan, stok tidak berubah". 3 tes unit baru untuk agregasi (melebihi stok ditolak; pas dengan stok lolos; dua produk diagregasi independen).
- Commit 2 (`feat:`, **PERUBAHAN PERILAKU DISENGAJA**) — aturan bisnis baru: satu produk hanya boleh muncul sekali per pesanan. Pilihan: Filament `->distinct()` pada `OrderItemsRepeater::getProductIdField()` (BUKAN pemeriksaan manual di `OrderFormValidator`) — dibaca dulu kode vendor `CanBeValidated::distinct()` (hanya baca): untuk nilai skalar, method ini membandingkan `$rawState` field terhadap seluruh state sibling repeater dan gagal dengan pesan `validation.distinct` bila ada duplikat; dipilih karena risiko paling kecil (mekanisme bawaan Filament, teruji framework, tidak menyentuh `OrderFormValidator`). Pesan galat dibuat jelas lewat `->validationMessages(['distinct' => __('resources/order.validation.duplicate_product')])` = "Each product can only appear once in an order." Tes `OrderItemsDuplicateProductTest` (Tahap 2-F commit `0ebd3dc`) DIUBAH DENGAN SENGAJA: dulu memin "tersimpan 2 baris qty 2+3", kini memin "ditolak validasi". Alur normal (`OrderFormTest::test_create_order_saves_only_items_with_quantity_above_zero`) dan `test_editing_a_new_order_updates_item_quantity` TIDAK diubah, tetap lulus.
- Commit 3 (`feat:`) — migrasi `database/migrations/2026_02_25_000000_add_unique_constraint_to_order_item_table.php`: `up()` memeriksa duplikat `order_id`+`product_id` (read-only, mengecualikan NULL) SEBELUM menambah `unique(['order_id','product_id'])`; bila ditemukan, lempar `RuntimeException` berisi daftar pasangan duplikat TANPA mengubah data; `down()` memanggil `dropUnique(['order_id','product_id'])`. Tabel `order_item` tidak memakai soft delete (diverifikasi dari migrasi pembuatnya). Diperiksa seluruh tes/factory/seeder (166 tes lulus saat itu, `RefreshDatabase` menjalankan migrasi ini terhadap database tes `:memory:` terisolasi): tidak ada yang membuat duplikat; `DatabaseSeeder.php` sudah memakai `$products->random()` tanpa pengembalian dengan komentar eksplisit "Pick unique products to avoid duplicate items per order" sejak sebelum batch ini — tidak perlu perbaikan data. Tes baru `OrderItemUniqueConstraintTest`: insert duplikat melempar `QueryException`; insert berbeda lolos. **Migrasi TIDAK dijalankan pada database lokal** — pemakai wajib menjalankan `php artisan migrate` sendiri.
- Commit 4a (`refactor:`) — PHPStan `method.deprecated` (5): dibaca docblock `@deprecated` vendor Filament 5.11.x (hanya baca) — ketiganya pembungkus 1:1 tanpa beda perilaku: `lazy()` → `live(onBlur: true)` (3 lokasi: `CategoryResource.php`, `OrderItemsRepeater.php`, `ProductForm.php`); `Repeater::getRawItemState()` → `getItemStateSnapshot()` (`OrderItemsRepeater.php`, signature identik); `BaseFilter::schema()` → `form()` (`OrderTable.php`, signature identik). PHPStan 12 → 7.
- Commit 4b (`refactor:`) — PHPStan `property.nonObject` (4): `OrderResource.php`/`ProductResource.php` (`getGlobalSearchResultDetails()`, `customer_id`/`category_id` nullable di skema — null BISA terjadi di alur nyata) diperbaiki dengan `?->` + `array_filter()` (baris detail dihilangkan, bukan diisi null) + 4 tes baru (`GlobalSearchResultDetailsTest`). `OrderStatsCalculator.php:33,35` (`$stats` dari agregat COUNT/SUM/AVG TANPA GROUP BY — null TIDAK BISA terjadi, selalu tepat satu baris) diperbaiki dengan anotasi tipe yang benar (`@var object{...}`), bukan ignore. PHPStan 7 → 3.
- Commit 4c (`refactor:`) — PHPStan `argument.type` (`ListProducts.php:43`, `Product::query()` diinfer union `Product|Builder<Product>` — ditampung ke variabel + `@var Builder<Product>` sebelum dioper ke `Table::query()`, tanpa mengubah query) dan `method.notFound` (`StatsOverviewCalculator.php:60`, false positif terverifikasi Tahap 2-A — diperbaiki NYATA dengan memisahkan `buildPeriodQuery()` per cabang tabel sehingga `$query` bertipe konkret `Builder<Order>` saat `notCancelled()` dipanggil, bukan union; 9 tes `StatsOverviewCalculatorTest`+`StatsOverviewWidgetTest` termasuk "unknown table falls back..." LULUS TANPA DIUBAH). `nullsafe.neverNull` (`InventoryService.php:110`) DIBUKTIKAN TIDAK AMAN dihapus: `(new Order())->status` benar-benar `null` secara empiris (diverifikasi tinker — Order tidak punya `$attributes` default di level PHP; default `'new'` hanya berlaku di kolom DB saat INSERT) — `?->` TETAP, PHPStan salah di sini, DIBIARKAN. PHPStan 3 → **1** (hanya `nullsafe.neverNull` ini).
- Commit 5 (`docs:`) — pembaruan dokumen ini.
- Tes: 164 lulus (setelah commit 1) → 164 (commit 2, tes diubah bukan ditambah) → 166 (commit 3, +2 constraint) → 166 (commit 4a, tidak ada tes baru) → 170 (commit 4b, +4 GlobalSearchResultDetailsTest) → 170 (commit 4c, tidak ada tes baru).
- PHPStan: 12 (sebelum 2-G) → 12 (commit 1-3, tidak menyentuh kategori PHPStan) → 7 (commit 4a) → 3 (commit 4b) → **1** (commit 4c).
- Catatan perilaku/risiko: DUA perubahan perilaku disengaja di batch ini — (1) overselling ditutup (commit 1, pesanan yang sebelumnya lolos karena tidak teragregasi akan mulai ditolak); (2) satu produk sekali per pesanan (commit 2, pesanan dua-baris-produk-sama yang sebelumnya tersimpan kini ditolak). Migrasi (commit 3) adalah PERUBAHAN SKEMA, belum berlaku sampai pemakai menjalankan `php artisan migrate`.

### C.2-I Batch 2-I: nota (invoice) tidak lagi memakai `@inject`

- **Langkah 1 (baca, tanpa ubah kode)**: `resources/views/invoice.blade.php` hanya memanggil DUA method service: `$paymentSettlementService->getPaidAmount($order)` dan `->getChangeAmount($order)` (keduanya dibagi 100 di view untuk konversi sen→rupiah, karena method ini mengembalikan SUM mentah dari SQL, bukan lewat accessor Eloquent). Satu-satunya tempat produksi yang merender view ini adalah `OrderTable::getPdfAction()` lewat `Blade::render('invoice', ['order' => $record])`. Tiga berkas tes merender view secara langsung lewat `view('invoice', ['order' => $order])->render()` tanpa mengirim data lain: `AcceptanceCriteriaTest::test_ac_002_...` dan `::test_ac_003_...`, serta `MultiPaymentTest::test_invoice_template_renders_with_multiple_payments`. `OrderTablePdfActionEagerLoadTest` **tidak pernah benar-benar merender Blade view ini** — aksinya diambil lewat `Action::getActionFunction()` dan dipanggil manual tanpa mengirim `StreamedResponse` yang dikembalikan, sehingga callback `streamDownload()` (tempat `Blade::render()` dipanggil) tidak ikut tereksekusi; tes ini hanya memeriksa eager-load relasi `payments`.
- Commit 1 (`test:`) — tes karakterisasi baru `InvoiceCharacterizationTest` mengunci angka pasti nota (nilai dibayar, rincian per metode dengan referensi, kembalian untuk tunai lebih bayar) lewat `PaymentSettlementService` sebagai sumber kebenaran. Hijau SEBELUM refaktor karena variabel `paidAmount`/`changeAmount` yang dikirim ke view diabaikan oleh `@php` lama (dihitung ulang dengan service yang sama).
- Commit 2 (`refactor:`) — `OrderTable` menambah method kecil `buildInvoiceViewData(Order $record): array` (memanggil `PaymentSettlementService` lewat `app()`, TIDAK disimpan sebagai properti — pola yang sama dipakai widget sejak Tahap 2-C) yang mengembalikan `['order' => ..., 'paidAmount' => ..., 'changeAmount' => ...]`; `getPdfAction()` memakai method ini sebagai pengganti `['order' => $record]`. `invoice.blade.php` kehilangan baris `@inject(...)` dan blok `@php` yang menghitung ulang `$paidAmount`/`$changeAmount` — sisa view tidak berubah sama sekali (memakai dua variabel itu seperti sebelumnya). Tes karakterisasi commit 1 tetap hijau TANPA DIUBAH. Tiga tes lama yang merender view langsung diperbarui HANYA pada bagian arrange (menambah `paidAmount`/`changeAmount` ke array yang dikirim ke `view()`); assertion-nya TIDAK diubah. Tes guard baru ditambahkan ke `InvoiceCharacterizationTest` (`test_invoice_view_does_not_use_inject`) yang membaca isi berkas `invoice.blade.php` dan menegaskan tidak ada `@inject` di dalamnya.
- Cek mutasi (sebelum commit 2 selesai): `@inject` dikembalikan sementara ke `invoice.blade.php` — tes guard merah (`Failed asserting that '... @inject ...' does not contain "@inject"`), lalu perubahan itu dibatalkan dan tes guard kembali hijau.
- `OrderTablePdfActionEagerLoadTest` tidak diubah dan tetap hijau (aksinya tidak pernah mengeksekusi `Blade::render()`, lihat Langkah 1 di atas — perubahan pada argumen `Blade::render()` tidak memengaruhi tes ini).
- Tes: 183 lulus (513 assertion) sebelum batch → 185 lulus (535 assertion) setelah commit 1 (+2 karakterisasi) → **186 lulus (536 assertion)** setelah commit 2 (+1 guard). PHPStan: tetap **1 error** (tidak berubah, batch ini tidak menyentuh kode yang dianalisis PHPStan selain `OrderTable.php` yang tidak memperkenalkan tipe baru).
- Catatan perilaku/risiko: TIDAK ADA perubahan perilaku. Angka dan format nota (jumlah dibayar, rincian per metode, kembalian) identik sebelum dan sesudah — satu-satunya perubahan adalah DI MANA nilai itu dihitung (pemanggil, bukan view).

### C.2-J Batch 2-J: tes nota memakai method produksi `OrderTable::buildInvoiceViewData()`

- Temuan: meski `OrderTable::buildInvoiceViewData()` sudah ada sejak Tahap 2-I dan dipakai `getPdfAction()`, tiga tes (`AcceptanceCriteriaTest::test_ac_002_...`/`::test_ac_003_...`, `MultiPaymentTest::test_invoice_template_renders_with_multiple_payments`) dan `InvoiceCharacterizationTest` masih menghitung ulang `paidAmount`/`changeAmount` sendiri (`->getPaidAmount($order) / 100`, dst.) di bagian arrange — jalur produksi (`buildInvoiceViewData()`) itu sendiri tidak ikut terjaga oleh tes-tes ini.
- Perubahan visibilitas: `buildInvoiceViewData()` diubah dari `protected static` menjadi `public static` — perubahan sekecil mungkin agar bisa dipanggil dari kelas tes di luar `OrderTable` (tidak ada subclass `OrderTable`, tidak ada risiko). Alternatif yang dipertimbangkan dan ditolak: memindahkan method ke kelas terpisah (area perubahan lebih besar untuk manfaat yang sama).
- Arrange di keempat tes diganti memanggil `OrderTable::buildInvoiceViewData($order)` langsung sebagai pengganti array manual; assertion pada `AcceptanceCriteriaTest`/`MultiPaymentTest` TIDAK diubah.
- Ditemukan DI TENGAH langkah ini (lewat cek mutasi di bawah): assertion lama di `InvoiceCharacterizationTest` yang memeriksa `number_format(100)` sebagai substring longgar pada seluruh HTML **tidak benar-benar menguji nilai baris TOTAL PAID** — baris TOTAL PRICE pada skenario yang sama kebetulan menampilkan angka yang sama (100), sehingga mutasi pada `paidAmount`/`changeAmount` tidak terdeteksi. Diperbaiki dengan helper `extractRowValue()` (regex yang mengambil isi `<td>` tepat setelah label baris tertentu, mis. "TOTAL PAID" vs "TOTAL PRICE") dan `assertSame()` pada nilai baris yang benar-benar dimaksud, bukan substring longgar. Perbaikan ini HANYA menyentuh tes milik Batch 2-I sendiri (`InvoiceCharacterizationTest`), bukan tiga tes lama (`AcceptanceCriteriaTest`/`MultiPaymentTest`) yang assertion-nya tetap tidak diubah sesuai instruksi.
- Cek mutasi: `/ 100` di `buildInvoiceViewData()` dihapus sementara (paidAmount/changeAmount jadi dalam sen, 100x lebih besar) → percobaan pertama ternyata SEMUA tes nota tetap hijau (lihat temuan di atas) → setelah `extractRowValue()`/`assertSame()` ditambahkan, `InvoiceCharacterizationTest` merah tepat seperti diharapkan (`Failed asserting that two strings are identical. -'100' +'10,000'`, dua kali) → `/ 100` dikembalikan, seluruh tes nota hijau lagi.
- Tes: 186 lulus (536 assertion) sebelum batch → **186 lulus (533 assertion)** setelah batch (jumlah tes sama; assertion bersih berkurang 3 karena tiga `assertStringContainsString`/`assertStringNotContainsString` yang longgar pada `InvoiceCharacterizationTest` diganti dua `assertSame()` yang lebih presisi). PHPStan: tetap **1 error** (tidak berubah).
- Catatan perilaku/risiko: TIDAK ADA perubahan perilaku produksi — satu-satunya perubahan produksi adalah visibilitas method (`protected` → `public`), tanpa mengubah logika di dalamnya.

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

#### D.1.f `app/Services` SETELAH Tahap 2-D (skrip D.1.c dijalankan ulang persis)

| Berkas | Sebelum 2-D | Sesudah 2-D |
|---|---|---|
| `Inventory/InventoryService.php` | 0 | 0 |
| `Orders/OrderCalculationService.php` | 0 | 0 |
| `Orders/OrderFormValidator.php` | 7 | 7 (di luar cakupan 2-D) |
| `Payments/PaymentSettlementService.php` | 7 | **0** (ber-DI) |
| `Reporting/ChartDataService.php` | 0 | 0 |
| `Reporting/DateRangeService.php` | 0 | 0 |
| `Reporting/OrderStatsCalculator.php` | 0 | 0 |
| `Reporting/StatsOverviewCalculator.php` | 0 | 0 |
| `Support/FilamentConfigurationService.php` | 1 | 1 (tetap static, keputusan B.5) |
| `Support/NotificationBodyBuilder.php` | 3 | 3 (tetap static, keputusan B.5) |
| **Total `app/Services`** | **18** | **11** |

`app/Filament` total method static: tetap **169**.

#### D.1.g `app/Services` SETELAH Tahap 2-E (skrip D.1.c dijalankan ulang persis)

| Berkas | Sebelum 2-E | Sesudah 2-E |
|---|---|---|
| `Inventory/InventoryService.php` | 0 | 0 |
| `Orders/OrderCalculationService.php` | 0 | 0 |
| `Orders/OrderFormValidator.php` | 7 | **0** (ber-DI) |
| `Payments/PaymentSettlementService.php` | 0 | 0 |
| `Reporting/ChartDataService.php` | 0 | 0 |
| `Reporting/DateRangeService.php` | 0 | 0 |
| `Reporting/OrderStatsCalculator.php` | 0 | 0 |
| `Reporting/StatsOverviewCalculator.php` | 0 | 0 |
| `Support/FilamentConfigurationService.php` | 1 | 1 (tetap static, keputusan B.5) |
| `Support/NotificationBodyBuilder.php` | 3 | 3 (tetap static, keputusan B.5) |
| **Total `app/Services`** | **11** | **4** |

`app/Filament` total method static: **169 → 170** (+1, `OrderPaymentsRepeater::sanitizeReferenceInData()` baru dari commit 2 — method baru milik Filament sendiri, bukan pengurangan dari service manapun).

**Koreksi (Tahap 2-F)**: baris Total di atas SEBELUMNYA salah tertulis "18 → 11" (nilai itu adalah baris Total tabel D.1.f/2-D, tertranskripsi ulang secara keliru, bukan hasil penjumlahan baris-baris tabel D.1.g ini sendiri). Setiap baris individual tabel ini sudah benar sejak awal (`OrderFormValidator.php` 7→0, lainnya tidak berubah); yang salah hanya baris Total-nya. Dikoreksi di sini menjadi **11 → 4** (0+0+7+0+0+0+0+0+1+3=11 sebelum; 0+0+0+0+0+0+0+0+1+3=4 sesudah — diverifikasi ulang dengan skrip D.1.c pada Tahap 2-F, lihat D.1.h), cocok dengan ekspektasi "`app/Services` 40 awal → 4 akhir".

#### D.1.h Angka static AKHIR (Tahap 2-F, skrip D.1.c dijalankan ulang persis)

| Berkas | Jumlah |
|---|---|
| `Inventory/InventoryService.php` | 0 |
| `Orders/OrderCalculationService.php` | 0 |
| `Orders/OrderFormValidator.php` | 0 |
| `Payments/PaymentSettlementService.php` | 0 |
| `Reporting/ChartDataService.php` | 0 |
| `Reporting/DateRangeService.php` | 0 |
| `Reporting/OrderStatsCalculator.php` | 0 |
| `Reporting/StatsOverviewCalculator.php` | 0 |
| `Support/FilamentConfigurationService.php` | 1 |
| `Support/NotificationBodyBuilder.php` | 3 |
| **Total `app/Services`** | **4** |

Perjalanan lengkap: **40** (baseline Tahap 2-A) → 18 (akhir 2-C) → 11 (akhir 2-D) → 4 (akhir 2-E, bertahan sampai 2-F — batch ini tidak mengubah kode produksi service apa pun). 4 sisa adalah **SELURUHNYA** milik `app/Services/Support/`: `FilamentConfigurationService.php` (1 method) dan `NotificationBodyBuilder.php` (3 method) — keduanya SENGAJA tetap static per keputusan B.5 (tidak ada rencana mengubah).

`app/Filament` total method static: **169 → 170**, tetap 170 di Tahap 2-F (tidak ada perubahan). Penyebab kenaikan dari 169: method baru `OrderPaymentsRepeater::sanitizeReferenceInData()` (`protected static function`, Tahap 2-E commit 2) — method BARU milik kelas Filament itu sendiri untuk menerapkan sanitasi referensi pembayaran, bukan method yang berpindah dari service manapun.

**Setelah Tahap 2-G**: `app/Services` TETAP **4** (diverifikasi ulang dengan skrip D.1.c; batch ini menambah method BARU — `sumQuantityByProduct()` di `OrderFormValidator.php` — tapi method itu `protected function` bukan static, jadi tidak menambah hitungan). `app/Filament` TETAP **170** (method `lazy()`/`schema()`/`getRawItemState()` yang diganti di commit 4a adalah pemanggilan method MILIK VENDOR Filament, bukan deklarasi method baru di kode proyek; `->distinct()` di commit 2 juga pemanggilan, bukan deklarasi method baru).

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

**Setelah Tahap 2-D**: **157 lulus, 442 assertion** (diverifikasi setelah commit 6 batch 2-D, sebelum commit docs ini). Riwayat per batch: 146 (17c8a11) → 148 (akhir 2-A) → 148 (akhir 2-B, murni pemindahan) → 149 (akhir 2-C) → 157 (akhir 2-D, sebelum docs).

**Setelah Tahap 2-E**: **160 lulus, 463 assertion** (diverifikasi setelah commit 4b, sebelum docs ini). Riwayat lanjutan: 157 (akhir 2-D) → 159 (commit 2, +2 tes jumlah 0/negatif, net +2 karena tes ke-2 persistence diubah bukan ditambah) → 160 (commit 3, +1 tes karakterisasi duplikat produk) → 160 (commit 4a/4b, tidak ada tes baru).

**Setelah Tahap 2-F**: **161 lulus, 472 assertion** (commit 1, +1 tes karakterisasi overselling; commit docs tidak menambah tes).

**Setelah Tahap 2-G**: **170 lulus, 481 assertion** (diverifikasi setelah commit 4c, sebelum docs ini). Riwayat lanjutan: 161 (akhir 2-F) → 164 (commit 1, +3 tes agregasi) → 164 (commit 2, tes diubah bukan ditambah) → 166 (commit 3, +2 tes constraint unik) → 166 (commit 4a, tidak ada tes baru) → 170 (commit 4b, +4 tes `GlobalSearchResultDetailsTest`) → 170 (commit 4c, tidak ada tes baru).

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

Catatan setelah 2-D: total `app/` **85 → 87** (skrip di atas dijalankan ulang persis). Dua baris baru perlu ditambahkan ke daftar folder (tidak ada di baseline Tahap 1 karena foldernya belum ada): `find app/Events -name '*.php' | wc -l` = 1 (`OrderStatusChanged.php`), `find app/Listeners -name '*.php' | wc -l` = 1 (`AdjustStockOnOrderStatusChange.php`). Semua baris lain tidak berubah.

Catatan setelah 2-E: total `app/` tetap **87** (tidak ada berkas kelas baru/hilang; batch ini hanya mengubah isi method dan menambah 2 method baru di berkas yang sudah ada — `sanitizeReferenceInData()` di `OrderPaymentsRepeater.php`).

Catatan setelah 2-F: total `app/` tetap **87** (batch ini hanya menambah 1 berkas tes, tidak ada berkas `app/` baru/hilang).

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

**Setelah Tahap 2-D**: **22 error** (turun dari 25). Turun pada commit 2 (PaymentSettlementService ke DI): 3 error `staticClassAccess.privateMethod` milik `PaymentSettlementService.php` hilang alami lewat `$this->`. Tetap 22 di commit 3 (fix eager-load), 4 (hapus `Order::payment()`), dan 6 (event stok) — diverifikasi tiap commit, tidak ada error baru. Sisa 22 = 4 `staticClassAccess.privateMethod` (`OrderForm.php`, di luar cakupan 2-D) + 18 lainnya (kategori sama seperti Tahap 1, lihat tabel kategori di laporan Tahap 1).

**Setelah Tahap 2-E**: **12 error** (turun dari 22). Tetap 22 di commit 1-3 (OrderFormValidator DI, aturan pembayaran, karakterisasi duplikat — tidak menyentuh kategori PHPStan apa pun). Turun ke 18 di commit 4a (`staticClassAccess.privateMethod` di `OrderForm.php`, -4). Turun ke 12 di commit 4b (`return.type` pada Builder generik, -6). Rincian 12 sisa: lihat tabel "Error PHPStan tersisa dan alasannya" di C.2-E.

**Setelah Tahap 2-F**: tetap **12 error** (batch ini hanya menambah 1 tes karakterisasi dan dokumentasi, tidak menyentuh kode produksi yang dianalisis PHPStan).

**Setelah Tahap 2-G**: **1 error** (turun dari 12). Tetap 12 di commit 1-3 (fix overselling, aturan distinct, migrasi constraint — tidak menyentuh kategori PHPStan). Turun ke 7 di commit 4a (`method.deprecated`, -5). Turun ke 3 di commit 4b (`property.nonObject`, -4). Turun ke **1** di commit 4c (`argument.type` -1, `method.notFound` -1; `nullsafe.neverNull` DIBIARKAN, dibuktikan tidak aman dihapus).

#### Tabel PHPStan akhir (kategori | awal 25 | akhir | alasan sisa)

| Kategori | Jumlah awal (Tahap 2-A, commit `17c8a11`) | Jumlah akhir (Tahap 2-G) | Alasan sisa |
|---|---|---|---|
| `staticClassAccess.privateMethod` | 7 | **0** | Diperbaiki `self::`/`$this->` (Tahap 2-A koreksi butir b, 2-D commit PaymentSettlementService, 2-E commit 4a `OrderForm.php`). |
| `return.type` | 6 | **0** | Diperbaiki anotasi PHPDoc generik/`@var` yang benar tanpa mengubah query (Tahap 2-E commit 4b). |
| `property.nonObject` | 4 | **0** | 2 kasus (`OrderResource`/`ProductResource`) null BISA terjadi (FK nullable) → diperbaiki `?->` + `array_filter()` + tes. 2 kasus (`OrderStatsCalculator`) null TIDAK BISA terjadi (agregat tanpa GROUP BY) → anotasi tipe yang benar. Semua di Tahap 2-G commit 4b. |
| `method.deprecated` | 5 | **0** | Pengganti resmi tersedia di Filament 5.11.x terpasang, perilaku identik (dibaca dari docblock `@deprecated` vendor) — diganti di Tahap 2-G commit 4a. |
| `argument.type` | 1 | **0** | `ListProducts.php`: anotasi `@var Builder<Product>` sebelum dioper ke `Table::query()`, tanpa mengubah query — Tahap 2-G commit 4c. |
| `nullsafe.neverNull` | 1 | **1** | `InventoryService.php:110` — DIBUKTIKAN lewat tinker bahwa `(new Order())->status` benar-benar `null` untuk Order baru yang belum disimpan (Order tidak punya `$attributes` default di level PHP). `?->` TETAP diperlukan; PHPStan salah/false positive di sini. Dibiarkan sesuai instruksi (hanya diperbaiki jika terbukti aman — di sini terbukti sebaliknya). |
| `method.notFound` | 1 | **0** | `StatsOverviewCalculator.php:60` — false positif terverifikasi (Tahap 2-A), diperbaiki NYATA dengan memisahkan `buildPeriodQuery()` per cabang tabel (Tahap 2-G commit 4c), bukan dengan ignore. |
| **Total** | **25** | **1** | |

Tidak ada `@phpstan-ignore` atau baseline ditambahkan sepanjang Tahap 2-A sampai 2-G.

### D.6 Lizard / PhpMetrics / jscpd

Belum dijalankan — di luar cakupan Tahap 2-A (hanya `docs/` dan `tests/`). Perintah siap dipakai saat batch kode produksi dimulai: `lizard app -l php`, `phpmetrics --report-html=<dir> app`, `npx jscpd app --reporters console,json --output <dir>` (parameter harus sama dengan baseline lama). Dijalankan oleh pengguna sendiri, bukan asisten.

### D.7 Ringkasan rentang `refactoring-selesai..HEAD` (Tahap 2-F)

- Jumlah commit: `git rev-list --count refactoring-selesai..HEAD` → **32**. Jumlah commit dalam rentang yang pesannya memuat trailer `Co-Authored-By: Claude` (`git log --grep="Co-Authored-By: Claude" --format="%H" refactoring-selesai..HEAD | wc -l`, dibandingkan dengan total `git log --format="%H" refactoring-selesai..HEAD | wc -l`): **32 dari 32** — seluruh commit di rentang ini memuat trailer tersebut.
- `git diff --shortstat refactoring-selesai..HEAD`: **52 files changed, 1372 insertions(+), 232 deletions(-)**.
- `git diff --name-status --diff-filter=A refactoring-selesai..HEAD -- app database`: **2 berkas baru** — `app/Events/OrderStatusChanged.php`, `app/Listeners/AdjustStockOnOrderStatusChange.php`. Tidak ada berkas baru di `database/` pada rentang ini (tidak ada migrasi yang dibuat/dijalankan).
- Jumlah kelas per area `app/Services` (`find app/Services/<Area> -name '*.php' | wc -l`, total 10, cocok dengan D.3):

  | Area | Jumlah kelas |
  |---|---|
  | Orders | 2 (`OrderCalculationService`, `OrderFormValidator`) |
  | Inventory | 1 (`InventoryService`) |
  | Payments | 1 (`PaymentSettlementService`) |
  | Reporting | 4 (`ChartDataService`, `DateRangeService`, `OrderStatsCalculator`, `StatsOverviewCalculator`) |
  | Support | 2 (`FilamentConfigurationService`, `NotificationBodyBuilder`) |
  | **Total** | **10** |

## E. Perbaikan UI/UX (Batch 2-H)

> Batch ini TERPISAH dari log struktural di bagian C — bukan refactoring (struktur kode tidak diubah untuk mencapai perilaku yang sama) dan bukan perbaikan bug, melainkan perbaikan UI/UX kecil atas keputusan pemilik tugas. Tidak menyentuh `DateRangeService`, widget statistik, atau logika bisnis lain di luar yang disebutkan.

### E.1 Hapus toggle tema ganda di topbar (`6ad3154`)

Aktivitas 15 (`docs/LOG-MODERNISASI.md`, commit `1b3f763`) menambah `renderHook(PanelsRenderHook::USER_MENU_BEFORE, ...)` di `AdminPanelProvider::configureAppearance()` yang merender `<x-filament-panels::theme-switcher />` kedua di topbar, selain toggle bawaan Filament yang sudah ada di menu profil. **Keputusan pemilik tugas**: ini dibatalkan — cukup satu theme switcher (bawaan, di menu profil). Hook dan `use` (`PanelsRenderHook`, `Blade`) yang jadi tak terpakai dihapus. `AdminPanelThemeSwitcherTest` diubah dengan sengaja: dulu menegaskan `fi-theme-switcher"` muncul 2 kali (topbar + menu profil), kini menegaskan muncul tepat 1 kali. `AdminPanelProviderThemeTest` (karakterisasi `hasDarkMode()`/`hasThemeSwitcher()`/dll.) tidak diubah — toggle bawaan tetap aktif seperti sebelumnya.

### E.2 Perjelas kartu Date Range di Dashboard (`98eb055`)

Kolom Date Range (`app/Filament/Pages/Dashboard.php`, paket `malzariey/filament-daterangepicker-filter`) sudah bisa diklik dan diganti, tetapi tidak tampak interaktif (tidak ada ikon atau teks bantu). Ditambahkan (dibaca dulu API trait `Concerns/HasRangePicker.php` dan `Fields/DateRangePicker.php` di `vendor/`): ikon kalender sebagai prefix (`->prefixIcon('heroicon-o-calendar-days')`, dari `Filament\Forms\Components\Concerns\HasAffixes`), teks bantu "Klik untuk mengubah rentang tanggal" (`->helperText(...)`, dari `Filament\Forms\Components\Concerns\HasHelperText`) lewat `resources/lang/en/pages/dashboard.php`, dan 6 pilihan cepat (hari ini, 7 hari terakhir, 30 hari terakhir, bulan ini, bulan lalu, tahun ini) lewat `->ranges([...])`. `defaultThisMonth()`, `autoApply()`, nama field `created_at`, dan format state yang diterima `StatsOverviewWidget` TIDAK diubah. Proyek ini hanya punya satu berkas bahasa (`resources/lang/en`, diverifikasi tidak ada `resources/lang/id` atau sejenis) sehingga tidak ada berkas bahasa lain yang perlu disentuh. Tes baru `DashboardFiltersFormTest` memverifikasi ikon/teks bantu/6 pilihan cepat dan bahwa nilai filter pada halaman Dashboard meneruskan rentang yang benar ke `StatsOverviewWidget` lewat mekanisme `pageFilters` bawaan Filament (`Filament\Pages\Page`). `StatsOverviewWidgetTest` tidak berubah.

### E.3 Pengelompokan Orders berdasarkan rentang nominal Total (`4371344`)

**Verifikasi satuan `total_price`** (sebelum menulis kode): `OrderTable::getTotalPriceColumn()` memakai `->money('IDR')` **tanpa** `divideBy` karena kolom membaca `$record->total_price` lewat accessor Eloquent, dan `Order::$casts['total_price'] = MoneyCast` (`app/Models/Order.php:79`) sudah membagi nilai mentah di DB (sen) dengan 100 saat `get()` — nilai yang diterima `->money('IDR')` sudah dalam rupiah. Sebaliknya, `Sum::make()->money('IDR', 100)` pada summarizer kolom yang sama memakai `divideBy=100` karena summarizer menjalankan `SUM()` mentah di SQL (melewati accessor), sehingga hasilnya masih dalam sen. Konsekuensi untuk Group baru: `getKeyFromRecordUsing`/`getTitleFromRecordUsing` menerima `$record` Eloquent (rupiah), sedangkan `scopeQueryByKeyUsing` bekerja di level query SQL mentah (sen) — batas rupiah dikali 100 kembali di sana.

Ditambahkan enum murni `App\Enums\OrderTotalRange` (4 rentang: <100rb, 100rb-<500rb, 500rb-<1jt, >=1jt) dipakai oleh Group kedua di `OrderTable::getGroups()` lewat `getKeyFromRecordUsing`/`getTitleFromRecordUsing`/`orderQueryUsing`/`scopeQueryByKeyUsing` (nama method dibaca dari `vendor/filament/tables/src/Grouping/Group.php`, Filament 5.2.2 terpasang). Group `created_at` yang sudah ada tidak diubah. Label rentang ditambahkan ke `resources/lang/en/resources/order.php`.

**Catatan arah urutan dalam mode grup** (didokumentasikan di tes, bukan bug produksi): saat `tableGrouping` aktif, Filament menyusun `ORDER BY` kolom grup dahulu lalu kolom sort reguler (`vendor/filament/tables/src/Concerns/HasRecords.php`), sehingga mengelompokkan dan mengurutkan pada kolom yang sama (`total_price`) membuat arah `sortTable()` tidak berpengaruh. Arah urutan grup dikendalikan lewat sufiks pada properti `tableGrouping` sendiri (`'total_price:desc'`), sesuai `CanGroupRecords::getTableGroupingDirection()` — dipakai di tes tanpa mengubah kode produksi.

Tes baru: `tests/Unit/OrderTotalRangeTest.php` (batas tepat tiap rentang) dan `tests/Feature/OrderTableTotalRangeGroupingTest.php` (lewat Livewire `App\Filament\Resources\Orders\Pages\ListOrders` — halaman resource admin, **bukan** `app/Livewire/Orders/ListOrders.php` yang untuk halaman publik): jumlah pesanan per kelompok nominal, group `created_at` tetap berfungsi, dan pengurutan kolom Total naik/turun baik tanpa maupun dengan pengelompokan.

### E.4 Tes dan kualitas kode

Setiap commit E.1-E.3 meninggalkan seluruh suite tes hijau (170 sebelum batch 2-H → 172 setelah E.2 → 183 setelah E.3), `vendor/bin/pint --dirty --test` lulus, dan PHPStan tetap di 1 error (`nullsafe.neverNull` di `InventoryService.php:110`, tidak berubah sejak Tahap 2-G — lihat D.5).
