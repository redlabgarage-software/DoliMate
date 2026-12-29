# DoliMate — Native AI Assistant for Dolibarr ERP

**Official Website, Documentation & Pro Edition:** [https://redlabgarage-software.github.io/DoliMate/](https://redlabgarage-software.github.io/DoliMate/)

DoliMate is a native, self-hosted AI assistant and receipt automation module for **Dolibarr ERP & CRM**. Built with pure PHP and cURL (zero Composer dependencies, no external proxy servers), it runs directly inside your Dolibarr installation using your own API key (**BYOK — zero monthly SaaS fees**) across **7 built-in AI providers** and **24 languages**.

## Supported AI Providers (BYOK)

1. **Google Gemini** — tested recommended model: **Gemini 4 Helium** (images, native PDF, audio, built-in Google Search Grounding)
2. **OpenAI (ChatGPT)** — native `/v1/responses` API (`store: false`), tested recommended model: **GPT-6 Sol** (supports both standard and newer reasoning models with tool calling and native PDFs)
3. **Anthropic Claude** — native Messages API & native PDF, tested recommended model: **Claude Haiku 5.5**
4. **Mistral AI (EU)** — GDPR-friendly EU provider with native PDF, tested recommended model: **Mistral 5 Flash**
5. **xAI (Grok)** — automatic client-side PDF-to-JPEG conversion (original PDF still attached to invoices), tested recommended model: **Grok 4.5**
6. **OpenRouter** — access multiple AI models with a single API key (native PDF)
7. **Ollama (100% Local — Experimental)** — editable Base URL (defaults to `http://localhost:11434/v1`), optional API key, and automatic client-side PDF-to-JPEG conversion. *(Experimental: local connection without API key and model listing are verified; full tool calling and receipt/PDF vision OCR are not fully tested and require capable local hardware and a tool+vision local model.)*

## Editions

- **DoliMate Lite (`v1.0.0` · 0 € · GPLv3+):**
  - Native AI chat inside Dolibarr (`module_dolimate-1.0.0.zip`) with all 7 AI providers
  - Read-only thirdparty, product, and invoice search
  - Receipt & PDF OCR to supplier invoice drafts for existing suppliers (up to 10 drafts/month) with original file attached
  - Built-in interactive User Guide, internal modal pop-up links, and 24 complete language packs
  - Ideal for verifying compatibility on your own server before upgrading

- **DoliMate Pro (`v1.1.0` · 49 € excl. VAT · One-Time Purchase):**
  - Unlimited supplier invoice drafts (`module_dolimate-1.1.0.zip`)
  - Global floating, resizable push side-panel with live Dolibarr page context
  - Thirdparty creation & updates with automatic 3-step company lookup across 5 official registries (**FI YTJ**, **FR api.gouv.fr**, **NO Brønnøysund**, **UK Companies House**, **EU VIES**) plus automatic public web contact search (built-in **Google Search Grounding** with Gemini, or optional free **Brave Search API** key for all other providers)
  - Country- and language-neutral AI accounting suggestions & account binding + opt-in inline supplier invoice accounting panel (GL-locked)
  - End-to-end customer invoicing & commercial proposals (create, edit/delete draft lines, validate, reopen to draft) + direct PDF email sending
  - Supplier invoice validation & full mobile PWA (install via *Add to Home Screen* — no App Store required) with camera compression and voice input

### Seamless Lite → Pro Upgrade
Do **not** uninstall Lite. Upload `module_dolimate-1.1.0.zip` directly over Lite in **Setup → Modules/Applications → Deploy/Install external module** (*Overwrite existing files*), then open DoliMate once (or toggle the module OFF/ON) so Pro hooks activate automatically. All API keys, settings, and chat history are preserved.

## Compatibility & Disclaimer

- **Tested Environments:** Officially tested on **Dolibarr 22.0.3** and **24.0.3** with **PHP 8.5**. Built with standard Dolibarr APIs (likely compatible with Dolibarr 20+ / PHP 8.1+, though older versions are not officially tested). Please test with free **DoliMate Lite** first.
- **Privacy (BYOK & Zero Telemetry):** DoliMate connects directly from your Dolibarr server to your chosen AI provider. Red Lab Garage Oy never processes, stores, or accesses your ERP data. Optional update checks fetch only a static version file from GitHub Pages with zero telemetry and can be disabled in Setup for air-gapped servers.
- **License & Liability (GPLv3+):** Provided **"AS IS"**, without warranty of any kind. AI models can make mistakes; the user is solely responsible for reviewing all AI-generated drafts, accounting suggestions, validations, and outgoing emails.
- **Updates & Support:** One-time purchase covers the `v1.x` release series (a future `v2.0` major series is a separate release). Best-effort email support for Pro: `software@redlabgarage.fi`.

---

Developed by **Red Lab Garage Oy** · [Visit DoliMate Website](https://redlabgarage-software.github.io/DoliMate/)
