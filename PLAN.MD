# DoliMate (`dolimate`) — Development Plan

## 1. Project Overview
DoliMate is a native PHP AI Assistant module for Dolibarr ERP (v20–v24, PHP 8.1+).
It provides an in-ERP chat interface, receipt OCR to supplier invoices, sales invoicing, and later an external API endpoint for mobile apps (Paja-Chat).

## 2. Strict Coding & Architecture Rules
- **Native PHP Only:** Always use Dolibarr's native PHP classes (`Societe`, `FactureFournisseur`, `Facture`, `DolibarrModules`, etc.). Do NOT use Dolibarr REST API calls internally.
- **Zero Dependencies:** Pure PHP + cURL only. No Composer packages or external SDKs.
- **Language & Translations:**
  - All code, variables, and comments MUST be in **English**.
  - ALL visible UI text MUST go through Dolibarr's translation system (`$langs->trans("...")`) using `langs/en_US/dolimate.lang` and `langs/fi_FI/dolimate.lang`. Never hardcode visible text.
- **Security & Permissions:** Always enforce the logged-in user's Dolibarr permissions (`$user->hasRight(...)`), use CSRF tokens (`newToken()`), and encrypt stored API keys.
- **Reference Logic:** If `_reference/n8n_workflow.json` exists, use it ONLY as a functional reference for AI prompts and VAT rounding rules. Never copy its HTTP/REST API calls, and add `_reference/` to `.gitignore`.

## 3. Phase 1: Beta (MVP) — COMPLETED
- [x] **Step 1 — Admin Setup (`admin/setup.php`):**
  - Provider selector: Google Gemini (default) / OpenAI.
  - Encrypted API key field.
  - Dynamic provider/model fetching from the selected provider's API via `ajax/get_models.php` (with "Refresh Models" button and default fallback e.g. `gemini-2.5-flash`).
  - "Test Connection" button (POST) that verifies the API key and shows a clear success/error message.
  - Files: `admin/setup.php`, `ajax/get_models.php`, `langs/en_US/dolimate.lang`, `langs/fi_FI/dolimate.lang`.
- [x] **Step 2 — AI Service (`class/aiservice.class.php`):**
  - Pure PHP cURL client supporting Gemini and OpenAI.
  - Support for text prompts, image/PDF file attachments (base64), and Tool/Function Calling.
  - Files: `class/aiservice.class.php`, `langs/en_US/dolimate.lang`, `langs/fi_FI/dolimate.lang`.
- [x] **Step 3 — Chat Interface (`chat.php` + `ajax/chat.php`):**
  - Clean, responsive chat page accessible from Dolibarr's top menu (`core/modules/modDolimate.class.php` with `dolimate->chat->read` permission).
  - Text input (Enter to send, Shift+Enter for newline), session history, "New Chat" reset, and CSRF-protected AJAX backend.
  - XSS-safe Markdown link rendering in chat messages.
  - File upload (JPG, PNG, PDF) with a client-side pop-up preview modal and clear option.
  - Calm, structured supplier invoice summary format enforced via system prompt.
  - Files: `core/modules/modDolimate.class.php`, `chat.php`, `ajax/chat.php`, `css/chat.css`, `js/chat.js`, `langs/en_US/dolimate.lang`, `langs/fi_FI/dolimate.lang`.
- [x] **Step 4 — Core ERP Tools (`class/aitools.class.php`):**
  - `search_thirdparty` & `create_thirdparty` (using `Societe`).
  - `create_supplier_invoice` (using `FactureFournisseur`): parses receipt data, creates draft supplier invoices with 6-decimal HT VAT rounding, and automatically attaches the uploaded receipt file permanently to the invoice's Documents tab.
  - Files: `class/aitools.class.php`, `ajax/chat.php`, `langs/en_US/dolimate.lang`, `langs/fi_FI/dolimate.lang`.

## 4. Phase 2: UX, Persistence & Mobile Readiness
- [x] **Step 5 — UX Polish & Expanded ERP Details — COMPLETED:**
  - Expanded thirdparty details returned and handled in ERP tools (`class/aitools.class.php`).
  - Native Dolibarr date formatting applied consistently across chat outputs.
  - In-app iframe modal popups for internal Dolibarr links clicked inside chat messages (`js/chat.js`, `css/chat.css`).
- [x] **Step 6 — Persistent DB Chat History & Navigation — COMPLETED:**
  - Persistent database-backed chat history (`sql/llx_dolimate_conversation.sql`, `sql/llx_dolimate_message.sql`).
  - Multi-conversation history management page (`history.php`) to browse, resume, and manage past chats.
  - Left sidebar menu integration in `core/modules/modDolimate.class.php` for quick navigation between Chat and History.
- [x] **Step 7A — Multi-File Attachments, Image Compression & Voice Recording — COMPLETED:**
  - Multi-file upload supporting multiple attachments (images, PDF, audio) in a single message (`js/chat.js`, `ajax/chat.php`, `class/aiservice.class.php`).
  - Client-side image compression before upload (receipts compressed to ~250 KB / max 1600px; general/sales images capped at max 2 MB).
  - Browser voice input using the `MediaRecorder` API, sent directly as audio to the AI.
- [x] **Step 7B — Mobile-First UI, PWA Standalone Mode & Direct Camera Capture — COMPLETED:**
  - Mobile-first responsive chat UI refinements for touch devices and small screens (`css/chat.css`, `chat.php`, `history.php`).
  - PWA standalone mode with `manifest.php`, `sw.js`, app icons (`img/icon-192.png`, `img/icon-512.png`, `img/apple-touch-icon.png`, `img/icon.svg`), and Apple mobile web app meta tags.
  - Direct camera capture button for quick receipt/document snapping on mobile.
- [x] **Step 8 — Company Registry Lookup (Finland YTJ + EU VIES) — COMPLETED:**
  - Modular company registry lookup (`class/registry.class.php`) with Finland PRH/YTJ v3 and EU VIES REST adapters, plus `lookup_company_registry` AI tool (`class/aitools.class.php`, `ajax/chat.php`) to verify and prefill thirdparty details.
- [x] **Step 8B — Public Company Contact Lookup (Gemini Google Search Grounding) — COMPLETED:**
  - Verified public contact lookup (`lookupPublicContacts` in `class/registry.class.php`, `geminiGroundedSearch` in `class/aiservice.class.php`, and `lookup_company_contacts` tool in `class/aitools.class.php`) to fetch publicly listed email, phone, and website URLs without guessing or fabricating addresses.
- [x] **Reliability & Performance Hardening — COMPLETED:**
  - Released PHP session lock (`session_write_close()`) in `ajax/chat.php` after authentication, permission checks, and CSRF verification so external AI/registry API calls never block other Dolibarr browser tabs.
  - Hardened database writes for UTF-8/`utf8mb4` compatibility with charset detection, sanitization, and safe fallback retries (`lib/dolimate.lib.php`, `ajax/chat.php`).
- [x] **AI-Created ExtraField Tracking — COMPLETED:**
  - Added the `dolimate_ai` boolean ExtraField on `facture_fourn` and `facture` (`core/modules/modDolimate.class.php`), automatically populated on AI-created invoices (`class/aitools.class.php`).
  - Controlled via the `DOLIMATE_TAG_AI_RECORDS` setup toggle in `admin/setup.php`.
- [x] **Supplier Invoice Payer Note Handling — COMPLETED:**
  - Enforced concise `note_private` content summaries on supplier invoices, appending `- Payer: [Name]` / `- Maksaja: [Nimi]` (localized) only when handwritten on the receipt/document or explicitly mentioned by the user (`ajax/chat.php`, `class/aitools.class.php`).
- [x] **PWA Direct Launch Fix — COMPLETED:**
  - Overrode Dolibarr core's `manifest.json.php` link tag (and Apple PWA tags) in `chat.php` so the installed PWA always opens directly to the DoliMate chat interface.
- [x] **Inline Supplier Invoice Accounting Panel — COMPLETED:**
  - Added an inline accounting account binding panel on `invoicesuppliercard` (`class/actions_dolimate.class.php`, `core/modules/modDolimate.class.php`).
  - Controlled via the opt-in `DOLIMATE_SUPPLIER_INVOICE_ACCOUNTING` setup toggle in `admin/setup.php` (default OFF); supports draft and validated supplier invoices unless already booked in the general ledger.
- [x] **AI Accounting Tools & Automatic Suggestions — COMPLETED:**
  - Added `search_accounting_accounts` and `bind_supplier_invoice_accounts` tools (`class/aitools.class.php`).
  - Automatically suggests matching accounting accounts from the active chart of accounts after supplier invoice draft creation and asks for confirmation before binding (`ajax/chat.php`).
- [x] **Complete ERP Document Lifecycle Tools — COMPLETED:**
  - Expanded `class/aitools.class.php` with full lifecycle tools: `update_thirdparty`, `get_supplier_invoice`, `manage_supplier_invoice_line`, `validate_supplier_invoice`, `get_customer_invoice`, `manage_customer_invoice_line`, `validate_customer_invoice`, `create_proposal`, `get_proposal`, `manage_proposal_line`, `validate_proposal`, and `reopen_to_draft`.
- [x] **Global Collapsible & Resizable Side Panel with Page Context — COMPLETED:**
  - Added a global floating assistant drawer via the `main` hook in `class/actions_dolimate.class.php` (configured via `DOLIMATE_FLOATING_WIDGET` in `admin/setup.php`) with `?embed=1` mode in `chat.php` and a horizontal-scroll desktop viewport layout.
  - Injects safe server-side page/card/list context (`page_context` in `ajax/chat.php`) so the assistant is aware of the currently viewed Dolibarr record or list.
- [x] **Tool-Loop Protection & cURL Timeouts — COMPLETED:**
  - Added bounded tool-calling loop protection and total execution time budgets with safe shutdown/timeout JSON error handling (`ajax/chat.php`), plus configurable cURL connect/request timeouts (`class/aiservice.class.php`).

## 5. Current Module File Structure
- `admin/about.php`
- `admin/setup.php`
- `ajax/chat.php`
- `ajax/get_models.php`
- `build/buildzip.php`
- `build/makepack-dolimate.conf`
- `chat.php`
- `class/actions_dolimate.class.php`
- `class/aiservice.class.php`
- `class/aitools.class.php`
- `class/registry.class.php`
- `core/modules/modDolimate.class.php`
- `css/chat.css`
- `dolimateindex.php`
- `history.php`
- `img/README.md`, `img/icon.svg`, `img/icon-192.png`, `img/icon-512.png`, `img/apple-touch-icon.png`
- `js/chat.js`
- `langs/en_US/dolimate.lang`
- `langs/fi_FI/dolimate.lang`
- `lib/dolimate.lib.php`
- `manifest.php`
- `sql/dolibarr_allversions.sql`
- `sql/llx_dolimate_conversation.sql`
- `sql/llx_dolimate_message.sql`
- `sw.js`
- `ChangeLog.md`, `COPYING`, `PLAN.MD`, `README.md`, `modulebuilder.txt`

## 6. Upcoming Roadmap & Backlog
- **External Webhook Channels:** Support external messaging/webhook integrations and an external JSON API endpoint (`api/chat.php`) for mobile clients.
- **Full Dolibarr Onboarding Wizard:** Guided first-time module setup and configuration wizard.
- **Optional Google Drive Archiving:** Automatic archiving of uploaded receipts and invoice documents to Google Drive.
- **Customer Invoice Email Sending:** Send validated customer invoices directly via email from chat.
- **Scheduled Daily Reports (Cron):** Automated periodic ERP summaries.
- **Additional Languages:** Translations for FR, ES, and DE.
- **Dolistore Release Readiness:** Final packaging, documentation, metadata, and QA checks for Dolistore publication.
