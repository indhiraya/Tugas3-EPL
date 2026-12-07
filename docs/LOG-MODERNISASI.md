# Log Modernisasi (bukan refaktoring)

Berkas ini mencatat aktivitas pemeliharaan perfektif/adaptif (pembaruan
dependensi, format kode, perubahan UI kecil) yang **bukan** refactoring
struktural. Log refactoring ada di `docs/LOG-REFACTORING.md`.

## Aktivitas 14: modernisasi dependensi dan format kode

### 14a. Pembaruan dependensi (27e85e8)

- Laravel 12.72.0 -> 12.75.0.
- league/csv 9.29.0 -> 9.29.1.
- symfony/html-sanitizer 7.4.23 -> 7.4.25.
- Paket patch lain: komponen Symfony, Carbon 3.15.1 -> 3.15.2, Guzzle,
  Monolog, ramsey/uuid.
- Advisory `composer audit` turun dari 39 menjadi 18, seluruh sisa
  advisory berada di paket Filament.
- Filament **sengaja ditahan** di `~5.11.0` (terpasang 5.11.3) dan
  Livewire tetap di 4.4.8.

**Alasan penahanan Filament/Livewire:** pembaruan penuh (46 paket,
termasuk Filament 5.12.5) membuat tes karakterisasi
`OrderFormTest::test_editing_a_new_order_updates_item_quantity` gagal.
Mengubah jumlah item pada pesanan baru menambah baris item duplikat
(baris lama qty 1 tetap ada, baris baru qty 3 ditambahkan sebagai baris
baru, bukan memperbarui baris lama).

**Pencarian penyebab (bisect):**
- Livewire tidak ikut naik pada pembaruan Filament yang diuji.
- Pembaruan Laravel saja (tanpa Filament) lulus tes.
- Pembaruan Filament memunculkan kegagalan di atas.
- Penyebab tepat di dalam kode Filament **belum diverifikasi**. Ada
  dugaan terkait advisory "Crafted repeated item keys can affect
  validation and disabled fields" (diperbaiki di Filament 5.12.0),
  tetapi dugaan ini **hanya berdasarkan judul advisory** dan belum
  diverifikasi dengan membaca kode/patch sebenarnya.

**Rekomendasi:** naik ke Filament 5.12.x setelah repeater item pesanan
pada aplikasi ini disesuaikan dan diuji ulang terhadap perilaku baru
tersebut.

**Relevansi advisory terhadap aplikasi ini:**
- Aplikasi memakai `ExportAction`/`Exporter` pada resource Category dan
  Product.
- Hasil grep terhadap `app/`: tidak ditemukan pemakaian `RichEditor`
  atau fitur tenancy.
- Advisory lain (selain yang disebut di atas) belum dinilai
  relevansinya.
- Status "terpapar advisory" (versi yang terpasang termasuk dalam
  rentang advisory) bukan berarti telah terbukti dieksploitasi di
  aplikasi ini.

### 14b. Format kode dengan Pint (murni format, tanpa perubahan perilaku)

Dijalankan hanya pada berkas yang berbeda dari `baseline-pre`:

- `93e9ac5` - 6 berkas di `app/`.
- `42906bb` - 7 berkas di `tests/`.
- `69ca783` - rapikan import `InventoryTrackingTest`.

### 14c. Pembersihan metadata tes usang (212f28b)

Tag doc-comment `@test` pada `InventoryTrackingTest` dihapus karena
redundan dengan awalan nama method `test_` dan memicu 5 peringatan
PHPUnit (metadata via doc-comment tidak didukung lagi mulai PHPUnit 12).

### Metrik

Diukur pada `69ca783`. Dibanding kondisi sebelum modernisasi (14a-14c),
perubahan metrik hanya **+2 NLOC** (dua pernyataan `use` yang
ditambahkan). Metrik lain identik.

## Aktivitas 15: toggle mode terang/gelap di topbar panel admin

**Tujuan:** menampilkan toggle mode terang/gelap bawaan Filament secara
langsung terlihat di topbar panel admin, bukan refactoring, melainkan
perubahan UI kecil (pemeliharaan perfektif). Tidak mengubah fungsi,
izin, query, atau data.

**Temuan sebelum perubahan:** toggle tema sudah aktif secara default di
Filament 5.11.x (`hasDarkMode()`, `hasThemeSwitcher()` bernilai `true`,
`isDarkModeForced()` bernilai `false`, `getDefaultThemeMode()` bernilai
`ThemeMode::System`), tetapi komponen `<x-filament-panels::theme-switcher />`
hanya dirender di dalam dropdown menu pengguna
(`vendor/filament/filament/resources/views/components/user-menu.blade.php`),
sehingga tidak langsung terlihat tanpa membuka menu tersebut.

**Hook yang dipilih:** `PanelsRenderHook::USER_MENU_BEFORE`. Dipilih
setelah membaca `vendor/filament/filament/resources/views/livewire/topbar.blade.php`
dan `vendor/filament/filament/src/View/PanelsRenderHook.php`: hook ini
dirender tepat sebelum komponen `<x-filament-panels::user-menu />`
dipanggil (lihat `user-menu.blade.php` baris 43), dan komponen tersebut
dipanggil dari dalam div `fi-topbar-end` yang sama dengan avatar menu
pengguna (`topbar.blade.php` baris 287). Hasilnya, konten hook ini
dirender pada baris flex yang sama, tepat di samping (sebelum) tombol
avatar menu, bukan di ujung `<nav>` seperti `TOPBAR_END` yang berada di
luar container tersebut.

**Pendekatan:** satu pemanggilan `renderHook()` di
`AdminPanelProvider::configureAppearance()`, memakai `Blade::render()`
untuk merender ulang komponen bawaan `<x-filament-panels::theme-switcher />`
yang sudah ada di vendor. Tidak ada berkas CSS/JS baru dan tidak ada
komponen Blade baru yang dibuat.

**Tes yang ditambahkan:**
- `tests/Unit/AdminPanelProviderThemeTest.php` - tes karakterisasi yang
  mengunci `hasDarkMode()`, `isDarkModeForced()`, `hasThemeSwitcher()`,
  dan `getDefaultThemeMode()` pada kode sebelum perubahan.
- `tests/Feature/AdminPanelThemeSwitcherTest.php` - tes fitur yang
  memverifikasi markup `fi-theme-switcher` kini dirender dua kali (satu
  di dalam dropdown menu pengguna, satu di topbar) pada halaman
  dashboard panel admin. Tes ini terbukti merah sebelum `renderHook()`
  ditambahkan, dan hijau setelahnya.

**Commit:**
- `cf6c6e1` - `test: karakterisasi mode tema default AdminPanelProvider`
- `1b3f763` - `feat: tampilkan toggle mode terang/gelap di topbar panel admin`

**Catatan:** verifikasi tampilan toggle secara visual di browser
(posisi, kontras, perilaku klik) dilakukan secara manual oleh mahasiswa,
bukan oleh Claude Code.

**Dibatalkan sebagian pada Batch 2-H (`6ad3154`):** toggle tambahan di
topbar (hook `PanelsRenderHook::USER_MENU_BEFORE` di atas) dihapus atas
keputusan pemilik tugas — cukup satu theme switcher, yaitu toggle bawaan
Filament di menu profil (tidak disentuh, tetap seperti semula).
`AdminPanelThemeSwitcherTest` diubah mengikuti keputusan ini (kini
menegaskan `fi-theme-switcher"` muncul tepat 1 kali, bukan 2). Lihat
`docs/REENGINEERING.md` bagian E.1 untuk rincian.
