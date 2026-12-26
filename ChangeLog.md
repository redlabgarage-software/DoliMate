# ChangeLog — DoliMate for [Dolibarr ERP & CRM](https://www.dolibarr.org)

## 1.0.0

First stable Dolistore release of DoliMate — Native PHP AI Assistant for Dolibarr ERP & CRM (Dolibarr 20–24, PHP 8.1+).

### Added
- **Unified Native PHP AI Service (`AIService`):** Pure PHP cURL client supporting Google Gemini and OpenAI with multimodal attachments (JPG, PNG, WebP, PDF, audio), tool/function calling, and automatic retries with short backoff and `Retry-After` support on transient HTTP errors (429, 502, 503, 504) and temporary cURL connection timeouts.
- **Global Collapsible & Resizable Side Panel:** Floating assistant drawer available across Dolibarr pages with automatic server-side page context awareness for cards and lists.
- **Receipt OCR & Supplier Invoicing:** Multi-file upload, 6-decimal tax-exclusive (`HT`) VAT rounding, draft supplier invoice creation via `FactureFournisseur`, permanent attachment of original receipts to the invoice Documents tab, concise payer note handling, and optional `dolimate_ai` extra field tracking.
- **Accounting Suggestions & Inline Binding:** AI chart-of-accounts search and supplier invoice account binding tools, plus an opt-in inline accounting binding panel on draft and validated supplier invoice cards.
- **Complete ERP Document Lifecycle:** Search, create, inspect, edit/delete draft lines, validate, and reopen (when unpaid and unbooked) supplier invoices, customer invoices, and commercial proposals.
- **Company Registry & Contact Enrichment:** Built-in Finland PRH/YTJ v3 and EU VIES VAT lookup adapters, plus verified public contact lookup via Gemini Google Search Grounding.
- **Mobile-First PWA & Voice Input:** Installable standalone Progressive Web App (`manifest.php`, `sw.js`, icons), direct mobile camera capture, client-side image compression, and browser voice recording.
- **Persistent Multi-Conversation History:** Database-backed conversation storage (`llx_dolimate_conversation`, `llx_dolimate_message`) with dedicated History management page and in-app Dolibarr link preview modals.
- **Admin Setup & About Experience:** Encrypted API key storage, dynamic provider model fetching, connection testing, collapsible Quick Start & API Key Guide, and polished About page with full documentation.
- **Localization:** Complete English (`en_US`) and Finnish (`fi_FI`) translations.
- **Dolistore Packaging:** Clean `build/buildzip.php` and `build/makepack-dolimate.conf` producing a self-contained `module_dolimate-1.0.0.zip` archive.
