# Smart Parking Demo System

- **Live Demo (Instant · Always-On):** https://koventhanventhan.github.io/smart-parking-demo/
- **Live PHP + SQLite Backend Demo:** https://smart-parking-demo.onrender.com *(Render Free Tier — first load may take ~30–50s to wake up)*

An independent, runnable **Smart Parking Operations Demo** built by **Gunaratnam Goventhan ** to demonstrate production-grade solutions for real-world parking management challenges: **ANPR entry/exit**, **deterministic fee calculation**, **idempotent payments**, **duplicate-entry prevention**, **manual review for low-confidence reads**, and **offline-first edge-to-cloud sync**.

> **Disclaimer:** This is an independent portfolio demonstration with simulated cameras, barriers, and payment gateways. It is not affiliated with any company and uses no third-party branding.

---

## Key Problems Solved

| Real-World Parking Challenge | How This System Handles It |
|---|---|
| **Duplicate entry for same vehicle** | Blocks creating a second active trip while an unclosed trip exists for the same plate |
| **Unpaid exit attempts** | Keeps the exit barrier closed until payment is confirmed (or duration is inside grace period) |
| **Double-clicked / retried payments** | Enforces a unique **idempotency key** per trip payment — retries never double-charge |
| **Low-confidence ANPR misreads** | Automatically routes reads with `< 80%` confidence to a **Manual Review** queue for operator correction |
| **Site internet outage** | Queues events locally while offline and replays them in order upon reconnection |
| **Accurate tariff calculation** | Configurable grace period, hourly round-up, and daily cap — verified by automated unit tests |
| **Customer support & dispute tracing** | Records a chronological **Event / Audit Log** for every entry, payment, exit, and blocked action |

---

## Architecture Overview

```mermaid
flowchart LR
    CAM["ANPR Camera & Barrier"] --> SITE["Site Service\n(C# / .NET 8 · Offline Queue)"]
    SITE -->|POST /?api=entry| API["Central API & Dashboard\n(PHP 8 / Laravel Mapping)"]
    API --> FEE["Fee Engine\n(Grace · Hourly · Daily Cap)"]
    API --> DB[("Database\nSQLite Demo / MySQL Prod")]
    API --> AUDIT["Event / Audit Log"]
```

- **Runnable Demo (`public/index.php` + SQLite):** Zero-dependency PHP 8 web app + JSON API so reviewers can run the entire workflow locally in under 2 minutes.
- **Static Browser Build (`docs/index.html`):** Client-side version with identical business logic and UI (backed by `localStorage`), ready for instant static hosting on **AWS Amplify** or **GitHub Pages**.
- **Edge Site Service (`dotnet/ParkingSiteService/`):** C# / .NET 8 console service simulating a Windows parking-site agent that forwards ANPR reads to the central API and queues events locally when offline.
- **Production Mapping (`laravel/` & `database/schema.mysql.sql`):** Demonstrates how the exact same business rules map cleanly to **Laravel + MySQL** using row-level locking (`lockForUpdate`), DB transactions, unique idempotency indexes, and composite query indexes for scale.

---

## Tech Stack

- **Backend / API:** PHP 8.2+ (standalone demo) & Laravel (production reference)
- **Site Agent:** C# / .NET 8 (`HttpClient`, local JSON offline queue)
- **Database:** SQLite (portable demo) & MySQL 8 (production schema with composite & unique indexes)
- **Frontend:** Responsive HTML5 / CSS3 / JavaScript (standalone static build included in `docs/`)

---

## Quick Start (Run Locally in 2 Minutes)

### 1. Run the Web Dashboard & API (PHP 8+ required — no Composer or DB server needed)

```bash
git clone https://github.com/koventhanventhan/smart-parking-demo.git
cd smart-parking-demo
php -S localhost:8080 -t public
```

Open **http://localhost:8080** in your browser.

### 2. Run the Fee Engine Unit Tests

```bash
php tests/FeeCalculatorTest.php
```

Expected output:

```text
PASS 10 min @ AED 10 => AED 0 (expected 0)
PASS 15 min @ AED 10 => AED 0 (expected 0)
PASS 16 min @ AED 10 => AED 10 (expected 10)
PASS 75 min @ AED 10 => AED 10 (expected 10)
PASS 76 min @ AED 10 => AED 20 (expected 20)
PASS 600 min @ AED 10 => AED 50 (expected 50)
```

### 3. Optional: Run the C# / .NET 8 Site Service

Keep the PHP server running on port `8080`, then in a second terminal:

```bash
cd dotnet/ParkingSiteService
dotnet run -- "DXB D 11111" JLT 98.5
```

To test offline resilience, stop the PHP server, run the command again (the event is stored in `offline-queue.json`), restart the PHP server, and replay the queue:

```bash
dotnet run -- --sync
```

---

## 2-Minute Demo Walkthrough

1. **Dashboard Overview:** Review active vehicles, collected revenue (AED), unpaid trips, and sync queue count across 4 UAE locations (`JLT`, `Al Qasba`, `The Beach JBR`, `Global Village`).
2. **ANPR Entry:** Submit a new plate (e.g., `DXB D 11111`, confidence `98.5%`) — barrier opens and trip is created.
3. **Duplicate Prevention:** Submit the same plate again — entry is blocked and logged.
4. **Fee Calculation:** Click **+30 minutes** twice — fee updates once past the 15-minute grace period.
5. **Unpaid Exit Guard:** Click **Exit Barrier** before paying — exit is blocked with the exact AED balance due.
6. **Idempotent Payment & Exit:** Click **Pay** (receipt reference generated); test **Card (decline test)** for failure handling; click **Exit Barrier** again — barrier opens and trip closes.
7. **Offline-First Queue & Sync:** Click **Simulate Offline**, perform an entry (queued locally), click **Go Online**, then **Sync Queue** to flush queued events in order.
8. **Low-Confidence Manual Review:** Submit a plate with confidence `62` — routed to `REVIEW`; correct the plate number and click **Approve / Correct Plate**.

---

## Project Structure

```text
smart-parking-demo/
├── public/
│   └── index.php                        # Standalone PHP + SQLite dashboard & JSON API
├── src/
│   └── FeeCalculator.php                # Fee rules: grace period, hourly round-up, daily cap
├── tests/
│   └── FeeCalculatorTest.php            # Automated unit tests for fee edge cases
├── docs/
│   └── index.html                       # Static browser demo (AWS Amplify / GitHub Pages ready)
├── database/
│   └── schema.mysql.sql                 # Production MySQL schema with constraints & indexes
├── dotnet/
│   └── ParkingSiteService/              # C# / .NET 8 site service (ANPR forwarder + offline queue)
│       ├── ParkingSiteService.csproj
│       └── Program.cs
└── laravel/                             # Sample production Laravel implementation
    ├── routes/api.php
    └── app/
        ├── Http/Controllers/ParkingTripController.php
        └── Models/Trip.php
```

---

## Production Design Highlights

- **Concurrency & Data Integrity:** Trip creation uses database transactions with `lockForUpdate()` to prevent race conditions on concurrent camera reads for the same plate.
- **Payment Safety:** `payments.idempotency_key` carries a `UNIQUE` constraint so retried gateway callbacks or double-taps cannot double-charge.
- **Query Performance at Scale:** Composite indexes on `(plate, status)`, `(location_id, status)`, `(entry_at)`, and `(status, created_at)` keep high-volume lookups fast.
- **Auditability:** Every operational action and blocked edge case writes to the audit log for rapid support investigation.

---

## Author

**Gunaratnam Goventhan **
GitHub: [@koventhanventhan](https://github.com/koventhanventhan)
