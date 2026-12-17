# SmartRental

**An AI-Powered Smart Rental Marketplace System with Liveability Scoring**

*Smarter rentals. Better living.*

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-Database-4479A1?logo=mysql&logoColor=white)
![Bootstrap](https://img.shields.io/badge/Bootstrap-5-7952B3?logo=bootstrap&logoColor=white)
![DeepSeek](https://img.shields.io/badge/AI-DeepSeek-4D6BFE)
![Status](https://img.shields.io/badge/Status-In%20Development-yellow)

SmartRental is a final-year project (FYP) that combines property discovery, location-based decision support, AI-assisted property enquiries and digital tenancy management within a unified web application.

Built for tenants, landlords and administrators, the platform supports the rental journey from finding a suitable property to managing agreements, rental payments and communication.

## Live Demo

> **Deployment status:** Pending — the live application link will be available after deployment.

<!-- After deployment, replace the status above with:
**Live application:** [Visit SmartRental](https://YOUR-DEPLOYED-DOMAIN)
-->

## Table of Contents

- [Live Demo](#live-demo)
- [Key Features](#key-features)
- [User Roles](#user-roles)
- [Rental Lifecycle](#rental-lifecycle)
- [AI and Liveability Scoring](#ai-and-liveability-scoring)
- [Technology Stack](#technology-stack)
- [System Architecture](#system-architecture)
- [Getting Started](#getting-started)
- [External Integrations](#external-integrations)
- [Project Structure](#project-structure)
- [Testing](#testing)
- [Development Status](#development-status)

## Key Features

| Feature | Description |
| :--- | :--- |
| Property Marketplace | Search and filter rental properties by location, budget, property type and availability. |
| Liveability Scoring | Evaluate access to nearby essential facilities using a transparent, weighted scoring model. |
| AI Property Assistant | Ask listing-specific questions using DeepSeek and structured retrieval-augmented generation (RAG). |
| Google Maps Grounding | Retrieve location-based context through a separate Maps grounding pathway. |
| Digital Tenancy Management | Submit applications, review proposals, acknowledge tenancy agreements and manage occupancy. |
| Rental Payments | Initiate online rental payments through ToyyibPay Sandbox, verify transactions and download PDF receipts. |
| Real-Time Messaging | Communicate through private landlord–tenant conversations powered by Laravel Reverb. |
| Payment Reminders | Receive rental due-date reminders through in-app notifications and Gmail integration. |
| Account Management | Manage profile details, passwords and account access. |
| Administrative Analytics | Monitor marketplace activity, financial records, listings, users and external API usage. |

## User Roles

| Visitor | Tenant | Landlord | Administrator |
| :--- | :--- | :--- | :--- |
| Browse listings | Apply for rentals | Manage listings | Manage user accounts |
| Search and filter | Ask AI about properties | Review applications | Moderate listings |
| View property details | Review agreements | Manage tenancies | Monitor transactions |
| View location information | Pay bills and view receipts | Monitor rent collection | View operational analytics |
| | Chat with landlords | Chat with tenants | Review audit records |

## Rental Lifecycle

```mermaid
flowchart TD
    A[Browse properties] --> B[Review listing and Liveability Score]
    B --> C[Submit rental application]
    C --> D{Landlord review}
    D -->|Rejected| E[Application closed]
    D -->|Approved| F[Reserve rental capacity]
    F --> G[Review digital tenancy agreement]
    G --> H[Tenant acknowledges agreement]
    H --> I[Activate tenancy]
    I --> J[Manage rental bills]
    J --> K[ToyyibPay checkout]
    K --> L[Verify and reconcile payment]
    L --> M[Download PDF receipt]
    I --> N[Tenancy termination / expiry]
    N --> O[Final settlement and confirmed handover]
    O --> P[Release allocated capacity]
```

The lifecycle diagram includes the intended termination and settlement workflow. Historical agreements, payments and relevant audit records are retained. Payment and termination operations are subject to authorization and eligibility checks.

## AI and Liveability Scoring

### 1. Liveability Score

SmartRental uses Google Places to identify nearby facilities. Geographic distances are calculated using the Haversine formula, and the nearest detected facility in each category is evaluated against distance bands.

| Category | Weight |
| :--- | ---: |
| Transportation | 30% |
| Healthcare | 20% |
| Education | 20% |
| Shopping | 15% |
| Safety | 15% |
| **Total** | **100%** |

The overall score ranges from 0 to 100 when all required category scores are available.

$$
S_{overall} = 0.30S_{transport} + 0.20S_{healthcare} + 0.20S_{education} + 0.15S_{shopping} + 0.15S_{safety}
$$

The score reflects proximity to detected facilities rather than overall neighbourhood quality. For example, the safety category reflects access to relevant facilities such as police stations; it is not a crime-risk assessment. Distances represent straight-line geographic distances, not road distances or travel times.

### 2. Ask AI — Structured Retrieval-Augmented Generation

The property assistant retrieves relevant listing information before generating responses with DeepSeek. Instead of relying solely on the language model's general knowledge, the retrieval service selects structured evidence from application records, such as pricing, availability, house rules and eligible liveability information.

```mermaid
flowchart TD
    A[User question] --> B[Intent classification]
    B --> C{Question type}
    C -->|Listing information| D[Structured retrieval from MySQL]
    D --> E[Eligibility checks and context selection]
    E --> F[Prompt construction]
    F --> G[DeepSeek LLM]
    G --> H[Property-specific answer]
    C -->|Maps-based location question| I[Google Maps Grounding]
    I --> J[Maps-based response]
    H --> K[Ask AI interface]
    J --> K
```

The Maps grounding pathway is separate from the DeepSeek prompt pipeline. Maps-derived content is handled according to applicable service restrictions. The assistant also supports multi-turn conversation context and can identify listing information that has not been provided.

**Implementation references:** [Liveability scoring](app/Services/LiveabilityScoreService.php), [AI orchestration](app/Services/AI/AskAIService.php), [structured retrieval](app/Services/AI/RelevantDataRetrievalService.php), [prompt builder](app/Services/AI/PromptBuilderService.php) and [Maps grounding](app/Services/AI/GoogleMapsGroundingService.php).

## Technology Stack

| Category | Technologies |
| :--- | :--- |
| Backend | PHP 8.5, Laravel 13 |
| Frontend | Blade, Bootstrap 5, JavaScript, Vite |
| Database | MySQL; isolated SQLite in-memory testing |
| Artificial Intelligence | DeepSeek API, structured RAG |
| Geospatial Services | Google Maps JavaScript API, Google Places, Google Maps Grounding |
| Payment Gateway | ToyyibPay Sandbox |
| Real-Time Communication | Laravel Reverb, Laravel Echo, private WebSocket channels |
| Email & Notifications | Gmail API, Laravel notifications, queues and scheduler |
| Documents | DomPDF |
| Data Visualization | Chart.js |
| Development Environment | Laragon, Composer, Node.js, npm |

## System Architecture

```mermaid
flowchart TB
    U[Visitors / Tenants / Landlords / Admins] --> UI[Blade + Bootstrap + JavaScript]
    UI --> APP[Laravel application]
    APP --> DB[(MySQL)]
    APP --> AI[Structured RAG service]
    AI --> DS[DeepSeek API]
    APP --> MAP[Google Maps / Places / Grounding]
    APP --> PAY[ToyyibPay Sandbox]
    PAY -->|Callback| APP
    APP --> PDF[DomPDF]
    APP --> Q[Queues and scheduler]
    Q --> MAIL[Gmail API]
    Q --> WS[Laravel Reverb]
    WS -->|Private channels via Echo| UI
```

The architecture separates business workflows, external integrations and resource authorization. Payment reconciliation distinguishes verified test payments, recorded platform fees, expected landlord allocations and actual settlements. Sandbox payments and receipts are demonstration records, not real fund transfers.

## Getting Started

### Prerequisites

- PHP 8.5 with MySQL PDO support
- Composer 2
- MySQL
- Node.js 24 LTS and npm
- Laragon (recommended for Windows development)
- SQLite PHP extensions (`pdo_sqlite` and `sqlite3`) for testing

### 1. Install dependencies

Open PowerShell in the cloned repository directory, start MySQL and create a dedicated empty development database.

```powershell
New-Item -ItemType Directory -Force -Path bootstrap/cache,storage/app/private,storage/app/public,storage/framework/cache/data,storage/framework/sessions,storage/framework/views,storage/logs | Out-Null
composer install
npm ci
```

### 2. Configure the environment

```powershell
if (!(Test-Path .env) -and (Test-Path .env.example)) { Copy-Item .env.example .env }
```

If the template is unavailable, create a local `.env` using the following baseline and update the database credentials.

```dotenv
APP_NAME=SmartRental
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=smartrental_dev
DB_USERNAME=your_local_mysql_user
DB_PASSWORD=

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
MAIL_MAILER=log
BROADCAST_CONNECTION=null
```

Never commit `.env`, OAuth tokens, API secrets or production credentials.

### 3. Initialize the application

For a fresh installation only, verify that the configured database is the intended local development database before running migrations. Do not regenerate an existing application key.

```powershell
php artisan key:generate
php artisan migrate
php artisan storage:link
npm run build
npm run build:admin-financial
php artisan serve --host=127.0.0.1 --port=8000
```

Open **http://localhost:8000**.

For frontend development, run the following in another terminal:

```powershell
npm run dev
```

Tenant and landlord accounts can be registered through the public application. To provision a local administrator:

```powershell
php artisan admin:provision
```

Sign in through `/admin/login`.

## External Integrations

Configure the relevant environment variables according to the repository configuration. Integrations may be enabled independently for local development.

| Integration | Environment variables |
| :--- | :--- |
| Google Maps / Places | `GOOGLE_MAPS_BROWSER_KEY`, `GOOGLE_MAPS_SERVER_KEY`, `GOOGLE_MAPS_MAP_ID` |
| DeepSeek | `LLM_PROVIDER=deepseek`, `LLM_API_KEY`, `LLM_MODEL` |
| Google Maps Grounding | `GOOGLE_MAPS_GROUNDING_ENABLED`, `GOOGLE_MAPS_GROUNDING_API_KEY` |
| ToyyibPay Sandbox | `PAYMENT_ENABLED`, `PAYMENT_MODE=sandbox`, `TOYYIBPAY_SECRET_KEY`, `TOYYIBPAY_CATEGORY_CODE`, `TOYYIBPAY_CALLBACK_URL` |
| Gmail API | `GMAIL_API_ENABLED`, `GMAIL_SENDER_EMAIL`, `GMAIL_OAUTH_CLIENT_ID`, `GMAIL_OAUTH_CLIENT_SECRET`, `GMAIL_OAUTH_REFRESH_TOKEN` |
| Laravel Reverb | `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`, `REVERB_ALLOWED_ORIGINS` |
| Reverb frontend | `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` |

Restrict browser keys to authorized origins, keep server credentials server-side, and rebuild or restart Vite after changing its environment variables.

For external payment callback testing, provide a publicly reachable URL ending in `/payments/toyyibpay/callback` (for example, through an authorized ngrok development tunnel). The browser return should use the origin from which the checkout session was initiated. Payment confirmation requires independent transaction verification.

### Background services

Run the required commands in separate terminals. Configure Reverb for local HTTP port 8080 and the actual frontend origin.

| Service | Command |
| :--- | :--- |
| Reverb server | `php artisan reverb:start --host=127.0.0.1 --port=8080` |
| Chat worker | `php artisan queue:work --queue=chat-broadcasts --tries=1 --timeout=15 --sleep=1` |
| Reminder / default worker | `php artisan queue:work database --queue=payment-reminders,default --timeout=60 --tries=3` |
| Scheduler | `php artisan schedule:work` |

Preview payment reminder eligibility without sending notifications:

```powershell
php artisan payment-reminders:dispatch --dry-run
```

Check tenancy termination command options before running any termination processing against an existing database:

```powershell
php artisan help tenancies:process-terminations
```

## Project Structure

```text
app/
├── Http/Controllers/      # HTTP request handling
├── Models/               # Eloquent data models
├── Policies/             # Resource authorization
└── Services/             # Business logic and integrations
    └── AI/               # Intent, retrieval, prompts and grounding
database/
└── migrations/            # Database schema history
resources/
├── views/                # Blade templates and PDF documents
├── js/                   # Frontend behavior
└── css/                  # Stylesheets
routes/                   # HTTP routes, channels and console routes
tests/                    # Unit, feature and frontend tests
```

## Testing

Automated tests must run against an isolated SQLite in-memory database with external integrations faked or mocked as appropriate. Confirm testing configuration before running the suite.

```powershell
php artisan test --env=testing
npm run test:maps
node --test tests/Unit/admin-financial-charts.test.js
```

A local demonstration can use separate browser profiles for tenant and landlord accounts, plus the administrator portal. Follow the rental lifecycle from listing discovery, Ask AI and application approval through agreement review, sandbox checkout, receipt download and marketplace monitoring.

## Development Status

SmartRental is an academic project under active development. Core marketplace, AI, rental payment, messaging and administration modules have been implemented according to project progress reports. Tenancy termination and final settlement, comprehensive integration testing, security hardening and deployment are part of the final development phase.

- Payment processing is configured for Sandbox demonstrations; production settlement is not enabled.
- Rental due-date notifications are supported in place of automatic bank deductions.
- Full end-to-end testing and deployment validation are pending.

## Author

**Zarith Asyraf**  
Final Year Project

---

*Developed for academic and demonstration purposes.*
