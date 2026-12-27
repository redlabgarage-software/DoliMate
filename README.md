# DoliMate for [Dolibarr ERP & CRM](https://www.dolibarr.org)

**Native PHP AI Assistant for Dolibarr — Pay Once, Bring Your Own API Key, Zero Monthly Fees.**

DoliMate integrates Google Gemini or OpenAI directly into your Dolibarr ERP & CRM using pure native PHP and cURL—with zero Composer dependencies, no external proxy servers, and no recurring subscription fees to DoliMate.

---

## Key Features (v1.0.0)

- **Global Collapsible & Resizable Side Panel with Page Context**
  - Open DoliMate from any Dolibarr page via the floating assistant button.
  - Automatically understands the currently open record or list (supplier invoices, customer invoices, third parties, proposals, orders, products, projects, and more) with one-click context detach.
- **Receipt OCR & Supplier Invoicing**
  - Upload receipts and supplier invoices (JPG, PNG, WebP, or PDF—single or multi-file).
  - Extracts vendor, dates, invoice reference, itemized lines, and VAT with 6-decimal tax-exclusive (`HT`) rounding.
  - Creates draft supplier invoices using Dolibarr's native `FactureFournisseur` class and permanently attaches the original receipt to the invoice's **Documents** tab.
  - Optional `dolimate_ai` extra field tagging to track AI-created financial documents.
- **Accounting Suggestions & Binding**
  - Searches your active Dolibarr chart of accounts and suggests matching expense/purchase accounts for newly created draft supplier invoices, binding them upon confirmation.
  - Includes an opt-in inline **Accounting Binding** panel directly on draft and validated supplier invoice cards (locked automatically once booked in the general ledger).
- **Sales Invoicing, Commercial Proposals & Document Lifecycle**
  - Create draft customer invoices (`Facture`) and commercial proposals (`Propal`) from natural-language prompts or attachments.
  - Add, edit, or delete lines on draft supplier invoices, customer invoices, and proposals.
  - Validate drafts or reopen validated (unpaid, unbooked) documents back to draft on explicit user confirmation.
- **Third-Party Management & Company Registry Enrichment**
  - Search, create, and update customers and suppliers (`Societe`).
  - Official **Finland PRH / YTJ v3** and **EU VIES** VAT registry lookups to verify and prefill legal names, business IDs, VAT numbers, and addresses.
  - Verified public contact lookup (email, phone, website) via Gemini Google Search Grounding.
- **Mobile-First PWA & Voice Input**
  - Install DoliMate directly on your mobile home screen as a standalone Progressive Web App (`manifest.php` + `sw.js`).
  - Direct mobile camera capture with client-side image compression (~250 KB receipt mode or high-quality 2 MB mode).
  - Browser voice recording (`MediaRecorder`) sent directly to the AI for hands-free invoicing and notes.
- **Persistent Chat History & In-App Previews**
  - Multi-conversation history stored in Dolibarr's database (`llx_dolimate_conversation` & `llx_dolimate_message`) with instant resume and delete.
  - Clickable Dolibarr links inside chat open in a convenient in-app preview modal.
- **Production Reliability**
  - Automatic retry with short backoff and `Retry-After` handling for transient AI API errors (HTTP 429, 502, 503, 504) and temporary connection timeouts.
  - Non-blocking PHP session handling (`session_write_close()`), bounded tool-calling loop protection, configurable cURL timeouts, and UTF-8/`utf8mb4`-safe database writes.

---

## Requirements

- **Dolibarr ERP & CRM:** version **20.0 – 24.x**
- **PHP:** version **8.1+**
- **PHP Extensions:** `curl` (required); `gd` and `fileinfo` (recommended for image handling)
- **AI API Key:** your own **Google Gemini** or **OpenAI** API key (billed directly by your chosen provider; Gemini offers a free tier and pay-as-you-go pricing)
- **Zero external dependencies:** no Composer packages, Node.js runtime, or third-party middleware required

---

## Installation & Setup Guide

### 1. Install via Dolibarr External Module Upload
1. Download the release package `module_dolimate-1.0.0.zip`.
2. Log in to Dolibarr as an administrator.
3. Go to **Home → Setup → Modules/Applications → Deploy/Install external app/module**.
4. Upload `module_dolimate-1.0.0.zip` and complete the installation.

### 2. Activate the Module
1. Go to **Home → Setup → Modules/Applications**.
2. Locate **DoliMate** (under *Other* modules) and switch it **ON**.
3. Click the gear icon next to DoliMate to open **DoliMate Setup**.

### 3. Configure Your AI Provider & API Key
1. Choose your AI provider (**Google Gemini** or **OpenAI**):
   - **Google Gemini:** create an API key at [https://aistudio.google.com/apikey](https://aistudio.google.com/apikey) (free tier or pay-as-you-go billing directly with Google).
   - **OpenAI:** create an API key at [https://platform.openai.com/api-keys](https://platform.openai.com/api-keys).
2. Paste your API key into the **API Key** field and click **Save**.
3. Click **Refresh Models** to fetch available models from your provider, select your preferred model (for example `gemini-2.5-flash` or `gpt-4o-mini`), and click **Save**.
4. Click **Test Connection** to confirm that your Dolibarr server can reach the AI provider.
5. Optionally adjust module toggles (AI extra field tagging, inline supplier invoice accounting binding, and global floating side panel).

> **Recommended Model:** For Google Gemini, use Google's fast, cost-effective everyday model — such as **Gemini Helium** (successor to Hydrogen / Flash) or the latest fast Gemini model returned by **Refresh Models** (for OpenAI, choose a fast mini-tier model such as `gpt-4o-mini`). Heavier, more expensive Pro-tier models are **not** needed for everyday DoliMate ERP tasks (receipt OCR, invoicing, accounting suggestions, and tool calls), keeping API costs minimal and responses fast.

### 4. Grant User Permissions
1. Go to **Users & Groups → Users** (or **Groups**) and open the **Permissions** tab.
2. Enable **Use DoliMate AI chat** (`dolimate->chat->read`) for internal users who should have access to DoliMate.
3. Ensure those users also have standard Dolibarr permissions for the ERP records they want DoliMate to read, create, edit, validate, or bind in accounting.

### 5. Optional: Install the Mobile PWA
1. Open DoliMate Chat (`/custom/dolimate/chat.php`) in Safari (iOS) or Chrome (Android).
2. Use **Add to Home Screen** / **Install App** to launch DoliMate directly in standalone mobile mode with camera capture and voice input.

---

## Privacy & Security

- **Direct Server-to-Provider Communication:** Requests are sent directly from your Dolibarr server over HTTPS to Google Gemini or OpenAI—no intermediate DoliMate cloud or proxy server is used.
- **Encrypted API Keys:** Your API key is stored encrypted in Dolibarr's database using Dolibarr's native `dolEncrypt()` / `dolDecrypt()` functions and is never displayed in plain text in the UI.
- **Native Dolibarr Permissions:** Every ERP read, creation, line edit, validation, reopen, and accounting action strictly enforces the logged-in user's native `$user->hasRight(...)` permissions.
- **Session, CSRF & Tenant Isolation:** All actions are restricted to authenticated internal users, protected with Dolibarr CSRF tokens (`newToken()`), and isolated per Dolibarr entity (`entity`) and user (`fk_user`).

---

## Languages

- English (`en_US`)
- Finnish (`fi_FI`)

Additional translations can be added under `langs/`.

---

## Author, Support & License

- **Publisher / Editor:** Red Lab Garage - Software (a division of Red Lab Garage Oy)
- **Website & Support:** [https://redlabgarage-software.github.io/DoliMate/](https://redlabgarage-software.github.io/DoliMate/)
- **Support Email:** [software@redlabgarage.fi](mailto:software@redlabgarage.fi)
- **Issue Tracker:** [https://github.com/redlabgarage-software/DoliMate/issues](https://github.com/redlabgarage-software/DoliMate/issues)
- **License:** GNU General Public License v3.0 or later (**GPLv3+**). See the `COPYING` file for full license text.
