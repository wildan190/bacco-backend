# Panduan Deploy Bacco Backend (CI/CD via GitHub Actions + Coolify)

Arsitektur ini memindahkan **100% proses build & kompilasi Docker ke GitHub Actions** (runner cloud gratis GitHub). Server VPS Coolify **TIDAK PERNAH NGE-BUILD**, hanya melakukan `docker pull` dan menjalankan container dalam hitungan detik.

---

## 1. Alur Kerja (Workflow)

```mermaid
flowchart LR
    A[git push master] --> B[GitHub Actions]
    B --> C[Build Docker Image di Cloud GitHub]
    C --> D[Push Image ke Docker Registry Lokal VPS]
    D --> E[Trigger Webhook Coolify]
    E --> F[Coolify VPS: docker pull dari registry lokal & run]
```

1. Anda melakukan `git push origin master`.
2. **GitHub Actions** (`.github/workflows/deploy.yml`) otomatis berjalan:
   - Mengambil source code.
   - Melakukan `docker build` (Composer install, PHP extensions, Nginx, dll) menggunakan CPU/RAM milik GitHub (gratis 2 Core CPU & 7GB RAM).
   - Mem-push image yang sudah jadi ke **Docker Registry lokal di VPS (`registry.phoenixtech.web.id/bacco-backend:latest`)**.
3. Setelah push image selesai, GitHub Actions memanggil webhook API Coolify.
4. **Coolify di VPS hanya mendownload (pull) image yang sudah jadi lalu me-restart container**.
   - Waktu deploy di VPS: **< 10 detik**.
   - Beban CPU VPS: **0% (tidak ada compile PHP/Composer di VPS)**.
   - Beban RAM VPS saat deploy: **0 MB lonjakan**.

---

## 2. Pengaturan di Coolify

Agar Coolify **tidak pernah mencoba build dari Dockerfile**:

### Jika menggunakan tipe "Docker Compose":
Di `docker-compose.yml`, service `app` sudah diarahkan langsung ke image:
```yaml
services:
  app:
    image: registry.phoenixtech.web.id/bacco-backend:latest
```
Coolify otomatis hanya menjalankan `docker compose pull && docker compose up -d`.

### Jika menggunakan tipe "Application" di Coolify:
1. Buka resource aplikasi di Coolify.
2. Pada bagian **Build Pack**, pilih **Docker Image** (bukan Dockerfile / Nixpacks).
3. Masukkan nama image:
   ```
   registry.phoenixtech.web.id/bacco-backend:latest
   ```

---

## 3. Setup Docker Registry Lokal & Autodeploy

### A. Buat Docker Registry di Coolify
1. Di Coolify: **+ New** -> **Docker Registry** (one-click service). Ini menjalankan `registry:3` dengan volume persisten `registry-data`.
2. Set domain publik, mis. `registry.phoenixtech.web.id` (buat DNS A record ke IP VPS). Coolify otomatis menerbitkan sertifikat TLS Let's Encrypt.
3. Buka service tersebut -> salin kredensial yang di-generate Coolify (variabel `REGISTRY_USERNAME` dan `REGISTRY_PASSWORD`).

### B. Izinkan Coolify Pull dari Registry Lokal
1. Sidebar **Registries** (atau **Servers -> [server] -> Registries**) -> **Log in**.
2. Pilih provider **custom registry** -> Registry: `registry.phoenixtech.web.id`, isi username & password dari langkah A.3.
3. Klik **Log in** (Coolify menjalankan `docker login` untuk user server).

### C. Simpan Kredensial untuk GitHub Actions
Di repo GitHub -> **Settings -> Secrets and variables -> Actions**, tambahkan:
- `REGISTRY_USERNAME`
- `REGISTRY_PASSWORD`

### D. Matikan Webhook Otomatis di GitHub Repo
Agar Coolify tidak langsung deploy saat push biasa (harus menunggu build di GitHub Actions selesai dulu):
1. Buka repo GitHub: [github.com/wildan190/bacco-backend](https://github.com/wildan190/bacco-backend)
2. Masuk ke **Settings** -> **Webhooks**.
3. Jika ada webhook bawaan yang mengarah ke `coolify.phoenixtech.web.id`, **hapus / uncheck event push**.
4. Di Dashboard Coolify, pastikan opsi **Auto Deploy** posisi **OFF**.

### E. (Opsional) Pull Benar-benar Lokal
Agar `docker compose pull` di VPS tidak keluar ke internet (hairpin NAT), tambahkan baris berikut di `/etc/hosts` VPS:
```
127.0.0.1 registry.phoenixtech.web.id
```
Dengan begitu pull image dibaca dari storage registry yang ada di VPS yang sama.

---

## 4. Alokasi Resource Runtime (Terkunci Sesuai Permintaan)

- **Total RAM**: Terkunci **< 700MB** (App 450MB + Redis 64MB).
- **Total CPU**: Terkunci **< 1.0 Core** (Max 0.70 Core di App).
- **Queue Worker**: 1 Worker (`numprocs=1`), istirahat 1 detik tiap job (`--rest=1`), memory limit 64MB.
- **Redis**: Dibatasi `--maxmemory 48mb` dan policy `allkeys-lru` (RDB snapshot dimatikan agar hemat memori).
- **Registry lokal**: service `registry:3` + volume `registry-data`. Storage bertambah seiring image/tag yang masuk, jadi lakukan retensi/cleanup berkala dan ikutkan `registry-data` ke backup.
