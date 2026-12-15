<?php
// penjualan_tambah.php ⤳ transaksi penjualan: pilih banyak barang, hitung harga + PPN, simpan lewat SP.
require_once __DIR__ . '/inc/auth.php';
cek_role([1, 3]);

$errors = [];
$errorTrigger = '';

// Ambil barang yang aktif dari view v_barang (definisi di database/05_view.sql).
$barang = db_all(
    "SELECT v.idbarang, v.nama, v.jenis, v.harga, v.stok
     FROM v_barang v
     WHERE v.status = 1
     ORDER BY v.nama"
);

// Ambil margin pertama yang statusnya aktif dari view v_margin_penjualan (database/05_view.sql).
$marginAuto = db_one(
    "SELECT m.idmargin_penjualan, m.persen
     FROM v_margin_penjualan m
     WHERE m.status = 1
     ORDER BY m.idmargin_penjualan
     LIMIT 1"
);

$idmarginAuto = $marginAuto ? (int) $marginAuto['idmargin_penjualan'] : 0;
$persenAuto   = $marginAuto ? (float) $marginAuto['persen'] : 0;

$baris = $_POST['baris'] ?? [];

// Proses penjualan keranjang (banyak barang sekaligus).
// Validasi margin, barang, dan stok dilakukan di sini (PHP), database nggak pakai error khusus.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Kumpulkan baris yang diisi jadi string CSV: "idbarang,jumlah,idbarang,jumlah,..."
    // Tanpa JSON, tanpa temporary table.
    $itemsCsv = '';
    $diminta  = []; // total kuantitas per barang (biar aman kalau barang sama muncul 2x).

    // Cek tiap baris form: barang harus dipilih dan jumlahnya lebih dari nol.
    foreach ($baris as $row) {
        $idbarang = (int) ($row['idbarang'] ?? 0);
        $jumlah   = (int) ($row['jumlah'] ?? 0);

        if ($idbarang <= 0 && $jumlah <= 0) {
            continue;
        }
        if ($idbarang <= 0) {
            $errors[] = 'Barang pada salah satu baris belum dipilih.';
            continue;
        }
        if ($jumlah <= 0) {
            $errors[] = 'Jumlah pada salah satu baris harus lebih dari nol.';
            continue;
        }

        $itemsCsv .= ($itemsCsv === '' ? '' : ',') . $idbarang . ',' . $jumlah;
        $diminta[$idbarang] = ($diminta[$idbarang] ?? 0) + $jumlah;
    }
                                                                            
    // Kalau nggak ada satu pun barang valid, gagal.
    if ($itemsCsv === '') {
        $errors[] = 'Minimal satu barang harus diisi.';
    }

    // Harus ada margin aktif.
    if ($idmarginAuto <= 0) {
        $errors[] = 'Belum ada margin aktif. Aktifkan margin di menu Margin Penjualan.';
    }

    // Cek barang aktif & stok cukup sebelum panggil SP.
    if (!$errors) {
        foreach ($diminta as $idbarang => $jumlahDiminta) {
            $barangDb = db_one(
                "SELECT b.status,
                        COALESCE((SELECT SUM(k.masuk - k.keluar) FROM kartu_stok k
                                  WHERE k.idbarang = b.idbarang), 0) AS stok,
                        b.nama
                 FROM barang b WHERE b.idbarang = ?",
                [$idbarang]
            );
            if (!$barangDb || (int) $barangDb['status'] !== 1) {
                $errors[] = 'Barang ' . e($barangDb['nama'] ?? ('#' . $idbarang)) . ' tidak aktif atau tidak ditemukan.';
            } elseif ((int) $barangDb['stok'] < $jumlahDiminta) {
                $errors[] = 'Stok ' . e($barangDb['nama']) . ' hanya ' . (int) $barangDb['stok']
                    . ', jumlah diminta ' . $jumlahDiminta . '.';
            }
        }
    }

    // Semua valid → panggil stored procedure penjualan.
    if (!$errors) {
        try {
            // Catat query buat log internal, lalu CALL sp_tambah_penjualan_keranjang (database/04_sp.sql).
            // SP ini yang insert penjualan + detail, hitung harga & PPN, lalu memicu trigger stok:
            // trg_penjualan_validasi_stok (cek stok) dan trg_penjualan_stok (kurangi stok / kartu_stok jenis K).
            catat_query(
                'CALL sp_tambah_penjualan_keranjang(?, ?, ?)',
                [id_user(), $idmarginAuto, $itemsCsv]
            );

            $stmt = $pdo->prepare('CALL sp_tambah_penjualan_keranjang(?, ?, ?)');
            $stmt->execute([id_user(), $idmarginAuto, $itemsCsv]);
            $hasil = $stmt->fetch();
            $stmt->closeCursor();

            // Kalau SP nggak balikin hasil, anggap gagal.
            if (!$hasil) {
                throw new RuntimeException('Transaksi tidak dapat diselesaikan.');
            }

            // Berhasil → flash + pindah ke halaman bukti transaksi.
            flash(
                'sukses',
                'Penjualan #' . $hasil['id_penjualan'] . ' berhasil diproses. Total ' . rupiah($hasil['total_pembayaran']) . '.'
            );
            redirect_dengan_log('penjualan_detail.php?id=' . (int) $hasil['id_penjualan']);
        } catch (PDOException $e) {
            // Error dari SP/trigger (misal stok kurang) → tampilkan pesan ramah.
            $errorTrigger = pesan_db($e);
        }
    }
}

// Tampilkan halaman form penjualan.
$JUDUL = 'Transaksi Penjualan';
$AKTIF = 'penjualan_tambah.php';
require __DIR__ . '/inc/header.php';
?>

<div class="panel">
    <h2>Transaksi Penjualan</h2>
    <p><small>
        Harga jual dihitung otomatis dari harga dasar ditambah margin yang aktif, lalu dikenakan PPN 11%.
        Gunakan <b>+ Tambah Barang</b> untuk membeli beberapa barang dalam satu transaksi.
        Stok akan otomatis berkurang setelah transaksi disimpan.
    </small></p>

    <?php foreach ($errors as $pesan): ?>
        <div class="alert alert-error"><?= e($pesan) ?></div>
    <?php endforeach; ?>

    <?php if ($errorTrigger !== ''): ?>
        <div class="alert alert-error">
            <b>Transaksi tidak dapat diproses:</b> <?= e($errorTrigger) ?>
        </div>
    <?php endif; ?>

    <?php if (!$marginAuto): ?>
        <div class="alert alert-error">Belum ada margin aktif. Aktifkan margin di menu Margin Penjualan.</div>
    <?php endif; ?>

    <form method="post" action="penjualan_tambah.php">
        <div class="form-grid">
            <div>
                <label>Margin <span class="teks-otomatis">otomatis</span></label>
                <input type="text" readonly tabindex="-1"
                       value="<?= $marginAuto ? e((float) $marginAuto['persen'] . ' %') : 'Belum ada margin aktif' ?>">
                <input type="hidden" name="idmargin" value="<?= (int) $idmarginAuto ?>">
                <small class="hint-otomatis">Margin diambil dari margin yang berstatus aktif.</small>
            </div>
            <div>
                <label>Dibuat Oleh</label>
                <input type="text" value="<?= e(nama_user() . ' (' . nama_role() . ')') ?>" disabled>
            </div>
        </div>

        <h3 class="mt">Daftar Barang</h3>
        <div id="pesanStok" class="alert alert-error" style="display:none"></div>
        <div class="tabel-wrap">
            <table id="tabelItem">
                <thead>
                    <tr>
                        <th>Barang</th>
                        <th class="angka">Harga Jual</th>
                        <th class="angka">Stok</th>
                        <th class="angka">Jumlah</th>
                        <th class="angka">Subtotal</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="baris-item">
                        <td>
                            <select name="baris[0][idbarang]" class="pilih-barang" onchange="isiHarga(this)">
                                <option value="">- pilih barang -</option>
                                <?php foreach ($barang as $b): ?>
                                    <?php $stok = (int) $b['stok']; ?>
                                    <option value="<?= (int) $b['idbarang'] ?>"
                                            data-harga="<?= (int) $b['harga'] ?>"
                                            data-stok="<?= $stok ?>"
                                            <?= $stok <= 0 ? 'disabled' : '' ?>>
                                        <?= e($b['nama']) ?> (<?= rupiah($b['harga']) ?><?= $stok <= 0 ? ' · habis' : '' ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td class="angka harga-jual-baris">Rp 0</td>
                        <td class="angka stok-baris">-</td>
                        <td class="angka">
                            <input type="number" name="baris[0][jumlah]" class="input-jumlah"
                                   min="1" value="1"
                                   onchange="hitungTotal()" oninput="hitungTotal()">
                        </td>
                        <td class="angka subtotal-baris">Rp 0</td>
                        <td><button type="button" class="btn btn-kecil btn-merah" onclick="hapusBaris(this)">X</button></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="form-aksi">
            <button type="button" class="btn btn-outline" onclick="tambahBaris()">+ Tambah Barang</button>
        </div>

        <div class="panel-putih panel mt">
            <div class="info-baris">
                <span>Margin: <b><?= $marginAuto ? e((float) $marginAuto['persen'] . '%') : '-' ?></b></span>
                <span>PPN 11%</span>
            </div>
            <div class="teks-kanan">
                <div>Subtotal: <b id="teksSubtotal">Rp 0</b></div>
                <div>PPN 11%: <b id="teksPpn">Rp 0</b></div>
                <div class="total-besar">Total Bayar: <span id="teksTotal">Rp 0</span></div>
            </div>
        </div>

        <div class="form-aksi">
            <button type="submit" class="btn" id="tombolProses" <?= !$marginAuto ? 'disabled' : '' ?>>Proses Penjualan</button>
            <a class="btn btn-outline" href="penjualan.php">Riwayat</a>
        </div>
    </form>
</div>

<script>
// Nomor baris berikutnya buat nama input dinamis.
let nomorBaris = 1;
const MARGIN_PERSEN = <?= (float) $persenAuto ?>;
const MARGIN_AKTIF = <?= $marginAuto ? 'true' : 'false' ?>;

// Format angka jadi rupiah.
function rupiah(n) {
    return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
}

// Isi stok waktu barang dipilih (tidak mengubah jumlah otomatis).
function isiHarga(select) {
    const baris = select.closest('.baris-item');
    const opsi = select.options[select.selectedIndex];
    const stok = opsi ? Number(opsi.dataset.stok || 0) : 0;

    baris.querySelector('.stok-baris').textContent = stok > 0 ? stok : '-';

    hitungTotal();
}

// Tambah satu baris barang baru.
function tambahBaris() {
    const tbody = document.querySelector('#tabelItem tbody');
    const awal = tbody.querySelector('.baris-item');
    const baru = awal.cloneNode(true);
    const n = nomorBaris++;

    baru.querySelector('.pilih-barang').name = 'baris[' + n + '][idbarang]';
    baru.querySelector('.pilih-barang').selectedIndex = 0;
    baru.querySelector('.input-jumlah').name = 'baris[' + n + '][jumlah]';
    baru.querySelector('.input-jumlah').value = 1;
    baru.querySelector('.input-jumlah').classList.remove('jumlah-error');
    baru.querySelector('.harga-jual-baris').textContent = 'Rp 0';
    baru.querySelector('.stok-baris').textContent = '-';
    baru.querySelector('.subtotal-baris').textContent = 'Rp 0';

    tbody.appendChild(baru);
    hitungTotal();
}

// Hapus baris, tapi sisakan minimal satu baris.
function hapusBaris(btn) {
    const semua = document.querySelectorAll('.baris-item');
    if (semua.length <= 1) {
        return;
    }
    btn.closest('.baris-item').remove();
    hitungTotal();
}

// Hitung harga jual, subtotal, PPN, dan cek stok (tanpa mengubah jumlah otomatis).
function hitungTotal() {
    let subtotal = 0;
    const peringatan = [];

    document.querySelectorAll('.baris-item').forEach(function (baris) {
        const select = baris.querySelector('.pilih-barang');
        const opsi = select.options[select.selectedIndex];
        const nama = opsi ? opsi.text.split(' (')[0] : '-';
        const hargaDasar = opsi ? Number(opsi.dataset.harga || 0) : 0;
        const stok = opsi ? Number(opsi.dataset.stok || 0) : 0;
        const input = baris.querySelector('.input-jumlah');
        const jumlah = Number(input.value || 0);

        const hargaJual = Math.round(hargaDasar + (hargaDasar * MARGIN_PERSEN / 100));
        const sub = hargaJual * jumlah;

        baris.querySelector('.harga-jual-baris').textContent = rupiah(hargaJual);
        baris.querySelector('.subtotal-baris').textContent = rupiah(sub);
        subtotal += sub;

        // Kalau barang dipilih dan jumlah melebihi stok, kasih tanda + pesan (tidak diubah).
        if (select.value !== '' && jumlah > stok) {
            input.classList.add('jumlah-error');
            peringatan.push(nama + ': stok tersedia ' + stok + ', jumlah diminta ' + jumlah + '.');
        } else {
            input.classList.remove('jumlah-error');
        }
    });

    const kotakPesan = document.getElementById('pesanStok');
    const tombolProses = document.getElementById('tombolProses');
    if (peringatan.length > 0) {
        kotakPesan.textContent = 'Jumlah melebihi stok — ' + peringatan.join(' | ');
        kotakPesan.style.display = '';
        if (tombolProses) tombolProses.disabled = true;
    } else {
        kotakPesan.textContent = '';
        kotakPesan.style.display = 'none';
        if (tombolProses) tombolProses.disabled = !MARGIN_AKTIF;
    }

    const ppn = Math.round(subtotal * 0.11);
    document.getElementById('teksSubtotal').textContent = rupiah(subtotal);
    document.getElementById('teksPpn').textContent = rupiah(ppn);
    document.getElementById('teksTotal').textContent = rupiah(subtotal + ppn);
}

// Hitung sekali saat halaman dibuka.
hitungTotal();
</script>

<?php require __DIR__ . '/inc/footer.php'; ?>
