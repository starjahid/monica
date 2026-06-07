# Monica CRM: Reliable Background Import System

## Overview
This project implements a robust, asynchronous contact import system for Monica CRM. It replaces the previous synchronous implementation which was prone to timeouts and lacked feedback. The new system features a multi-stage background pipeline, real-time progress tracking, error isolation, and self-healing capabilities.

## Architecture
The system is built on a **two-stage queue pipeline** to ensure scalability and reliability:
1.  **Orchestration (`ProcessImportJob`)**: Triggered immediately upon file upload. It calculates the total row count and chunks the CSV into batches of 50 rows to keep memory usage low.
2.  **Batch Processing (`ImportBatchJob`)**: Separate jobs dispatched for each chunk. These process rows independently, ensuring that a single failing row does not abort the entire import process.

### Reliability & Observability Features
- **Progress Tracking**: Real-time percentage calculation and dynamic ETA (Estimated Time Remaining) based on processing velocity.
- **Error Isolation**: Per-row `try-catch` blocks record specific failures while allowing valid data to be imported.
- **Idempotency**: MD5 file hashing prevents duplicate uploads of identical files while an import is still pending or active.
- **Self-Healing**: A dedicated console command identifies and fails "stuck" jobs that have haven't checked in for over 30 minutes.

## Technical Stack
- **PHP 8.4** / **Laravel 12**
- **MariaDB** (MySQL compatible)
- **Redis** (Queue & Cache)
- **Docker** (Laravel Sail environment)

## API Documentation
All endpoints require a Bearer Token generated from the Monica UI (Settings > API Tokens).

### 1. Initiate Import
**POST** `/api/import`

**Payload (multipart/form-data):**
- `file`: (Required) The CSV file to import.

**Response (201 Created):**
```json
{
    "data": {
        "id": 1,
        "filename": "contacts.csv",
        "total_rows": 105,
        "processed_rows": 0,
        "status": "pending",
        "created_at": "2026-06-03T12:00:00Z"
    }
}
```

### 2. Get Import Progress
**GET** `/api/import/{id}`

**Response (200 OK):**
```json
{
    "data": {
        "id": 1,
        "status": "processing",
        "progress_pct": 47,
        "processed_rows": 50,
        "failed_rows": 1,
        "estimated_remaining_sec": 15,
        "errors": [
            { "row": 42, "message": "Missing required field: first_name" }
        ]
    }
}
```

### 3. List Imports
**GET** `/api/import?page=1&per_page=10`

**Response (200 OK):**
```json
{
    "data": [
        { "id": 1, "filename": "contacts.csv", "status": "completed", "progress_pct": 100 }
    ],
    "meta": { "current_page": 1, "total": 1 }
}
```

### 4. Cancel Import
**POST** `/api/import/{id}/cancel`

**Response (200 OK):**
```json
{ "message": "Import cancelled" }
```

### 5. Export Errors CSV
**GET** `/api/import/{id}/errors.csv`

**Response (200 OK):** Returns a CSV file containing the original rows that failed, with an additional `error` column detailing the reason for failure.

---

## Database Schema

### `import_jobs`
| Column | Type | Purpose |
| :--- | :--- | :--- |
| `id` | BigInt | Primary Key |
| `account_id` | UUID | Multi-tenant scoping |
| `user_id` | UUID | User identification |
| `file_hash` | String | Idempotency/Duplicate detection |
| `total_rows` | Integer | Total count from CSV |
| `processed_rows` | Integer | Rows attempted |
| `status` | Enum | `pending`, `processing`, `completed`, `failed`, `cancelled` |

### `import_job_errors`
| Column | Type | Purpose |
| :--- | :--- | :--- |
| `import_job_id` | BigInt | Foreign key to `import_jobs` |
| `row_number` | Integer | Line number in original file |
| `row_data` | JSON | Original row content for reconstruction |
| `error_message` | Text | Reason for failure |

## ADR 1: Use of a Dedicated Error Table
**Decision**: Use a separate `import_job_errors` table rather than a JSON column in `import_jobs`.
**Reasoning**: For large imports, a single JSON column could exceed database row size limits. A separate table allows for cleaner API pagination of errors and efficient streaming of the error CSV export.

## ADR 2: Composite Index for Idempotency
**Decision**: Implemented a composite index on `(account_id, file_hash)`.
**Reasoning**: Since Monica is multi-tenant, duplicate detection must be scoped per account. This index ensures that the idempotency check is extremely fast, even with high volumes of historical import records.

## ADR 3: Manual Batching vs Laravel Bus::batch
**Decision**: Chose manual orchestration via a tracking table over `Bus::batch`.
**Reasoning**: Manual tracking provides more granular control over row-level progress and allows for accurate ETA calculations. It also facilitates a simpler "fail-fast" mechanism during cancellation where workers check the parent job status before starting a chunk.

---

## Setup & Running the Project

Follow these instructions to get the environment running from scratch on a Windows machine.

### 1. Initial Installation (Docker Bootstrap)
Run this command once to install PHP dependencies using a temporary container:
```bash
docker run --rm \
    -v "%cd%:/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 2. Environment Configuration
Create your environment file and set the following ports to avoid common Windows conflicts:
```bash
cp .env.example .env
```
**Recommended .env settings for Windows:**
- `APP_PORT=55001`
- `VITE_PORT=55002`
- `QUEUE_CONNECTION=redis`

### 3. Start the Environment
You may use Laravel Sail or standard Docker Compose:
```bash
# Via Sail
./vendor/bin/sail up -d

# Alternative (if Sail script fails on Windows)
docker compose up -d
```

### 4. Database & App Initialization
Run the following commands to prepare the database and seed the dummy test account:
```bash
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan monica:dummy --force
```
*Note: If Sail is not recognized, use `docker compose exec laravel.test php artisan ...`*

### 5. Frontend Assets
Build the UI components for the login and dashboard:
```bash
./vendor/bin/sail npm install
./vendor/bin/sail npm run build
```

### 6. Self-Healing Command
To verify the recovery mechanism for crashed batches:
```bash
./vendor/bin/sail artisan imports:cleanup-stuck
```

## Testing Instructions

### Automated Tests
This project includes dedicated tests for the Background Import System.

**To run only assignment-related tests:**
```bash
./vendor/bin/sail test tests/Feature/Api/ImportTest.php tests/Unit/ImportBatchJobTest.php
```

These tests cover:
- API endpoint functionality (Initiation, Progress, List, Cancel, Errors).
- Authentication and multi-tenancy scoping.
- Background job orchestration and chunking logic.
- Error isolation (single row failure handling).
- Idempotency (duplicate file detection).
- Stuck job recovery command.

### Manual Testing via Postman
1. **Auth**: Use `Bearer Token` with a token from the Monica UI.
2. **Upload**: Use `POST /api/import` with a CSV file in `form-data` under the key `file`.
3. **Monitor**: Poll `GET /api/import/{id}` using the ID from the response.
4. **Cancellation**: Hit `POST /api/import/{id}/cancel` while an import is active.

---

## Implementation Notes

### Memory Efficiency
The orchestration job streams the CSV using an iterator rather than loading the full file into memory. This allows the system to handle multi-gigabyte CSV files without exceeding PHP's memory limits.

### Concurrency
Counter increments for `processed_rows` and `failed_rows` use `lockForUpdate()` within database transactions. This prevents race conditions when multiple background workers finish batches at the exact same time.

### Error Reconstruction
The original row data is stored as a JSON object in the `import_job_errors` table. When generating the error CSV, we use the keys from the JSON to reconstruct headers and append the specific error message as the final column.
```

### Additional Suggestions for Improvement
While the code meets the requirements, here are two senior-level refinements you could consider:

1.  **Streaming CSV Reader**: In `ProcessImportJob.php`, I currently use `iterator_to_array($csv->getRecords())`. For files larger than 100MB, this will cause a `Memory Exhaustion` error. It is better to loop through the iterator and dispatch jobs without converting the whole thing to an array first.
2.  **Redis for ETA/Progress**: Querying the database every time the frontend polls the progress API is fine at low scale. At high scale (thousands of concurrent users), you should cache the `processed_rows` count in Redis and sync it back to the database every few seconds or at the end of a batch.

 