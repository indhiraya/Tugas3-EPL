# Reengineering cafe-pos — Tahap 1 & 2-A

Branch kerja: `reengineering-epl`. Titik awal: commit `17c8a11`. Tahap ini (1 dan 2-A) tidak mengubah `app/`, `database/`, `routes/`, `config/`, `resources/` — hanya menambah `docs/` dan `tests/`.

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

## B. Keputusan target arsitektur (kerangka, diisi per batch pelaksanaan)

> Bagian ini sengaja kosong pada Tahap 2-A. Diisi saat setiap batch refactoring dieksekusi (Tahap 2-B dst.), dengan format: keputusan, alasan, file terdampak, perubahan perilaku (jika ada).

- (i) Lapisan Action untuk ganti status / tambah pembayaran — _belum diputuskan_.
- (ii) Service statis → instance/DI — _belum diputuskan_.
- (iii) Event domain `OrderStatusChanged` + listener non-queue untuk stok — _belum diputuskan_.
- (iv) Modul pelaporan terpisah (Chart/Stats) — _belum diputuskan_.
- (v) Pengelompokan `app/Services` per area — _belum diputuskan_.
- (vi) Constraint unik `order_item(order_id, product_id)` — _belum diputuskan, lihat D.4 untuk data pendukung_.

## C. Log langkah (kerangka, diisi per commit)

> Satu entri per commit, format sama dengan `docs/LOG-REFACTORING.md`: Aktivitas, Smell/Alasan, Teknik, File berubah, Tes, Bukti angka, Catatan perilaku/risiko.

## D. Metrik "sebelum reengineering" (hanya angka hasil ukur, Tahap 2-A)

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

### D.4 Duplikat data `order_item` (SELECT read-only, `php artisan tinker`)

```
SELECT order_id, product_id, COUNT(*) AS c FROM order_item GROUP BY order_id, product_id HAVING c > 1
```

Hasil: **0 baris duplikat** dari total **181 baris** di tabel `order_item` (database lokal saat ini). Tidak ada test yang membuat dua `OrderItem` dengan `order_id`+`product_id` sama pada order yang sama (diverifikasi lewat pencarian `items()->create(` di seluruh `tests/`).

### D.5 PHPStan level 8

**25 error** (`vendor/bin/phpstan analyse -c phpstan.neon --no-progress --error-format=json`, exit code 1). Keluaran JSON lengkap disimpan di `%TEMP%\phpstan-sebelum.json` (di luar repo, tidak dikomit). Kategori terbesar: `staticClassAccess.privateMethod` (7, dari `OrderForm.php` dan `PaymentSettlementService.php` — diperbaiki dengan `self::`/`$this->`, **bukan** dengan DI, sesuai koreksi Tahap 2-A butir (b)).

### D.6 Lizard / PhpMetrics / jscpd

Belum dijalankan — di luar cakupan Tahap 2-A (hanya `docs/` dan `tests/`). Perintah siap dipakai saat batch kode produksi dimulai: `lizard app -l php`, `phpmetrics --report-html=<dir> app`, `npx jscpd app --reporters console,json --output <dir>` (parameter harus sama dengan baseline lama).
