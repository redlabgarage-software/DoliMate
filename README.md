# DoliMate — Native AI Assistant for Dolibarr ERP

**Official Documentation & Pro Edition:** [https://redlabgarage-software.github.io/DoliMate/](https://redlabgarage-software.github.io/DoliMate/)

DoliMate is a native, self-hosted AI assistant and receipt automation module for **Dolibarr ERP & CRM**. It runs directly inside your Dolibarr installation using your own API key (**BYOK — zero monthly SaaS fees**) with **5 supported AI providers**:

- **Google Gemini** (images, PDF, voice, Google Search Grounding)
- **OpenAI (ChatGPT)**
- **Anthropic Claude** (native Messages API: text, images, PDF, tool calling)
- **Mistral AI (EU)** (GDPR-friendly European option)
- **Custom OpenAI-Compatible Endpoint** (Ollama, OpenRouter, DeepSeek, Groq, Azure, or self-hosted LLMs)

## Editions

- **DoliMate Lite (0 € · GPLv3+):** Native AI chat inside Dolibarr (all 5 AI providers), read-only thirdparty/invoice search, receipt/PDF OCR to supplier invoice drafts for existing suppliers, internal modal links, and 24 languages. Ideal for verifying compatibility on your server before upgrading.
- **DoliMate Pro (49 € excl. VAT · One-Time Purchase):** Unlocks the global floating side-panel with live page context, new thirdparty creation + multi-country company registries (FI YTJ, FR api.gouv.fr, NO Brønnøysund, UK Companies House, EU VIES + global Google Search Grounding), AI accounting suggestions & opt-in inline supplier invoice accounting panel, end-to-end customer invoicing + direct PDF email sending, invoice validation, and full mobile PWA + camera + voice support.

Upgrading from Lite to Pro takes 15 seconds: upload the Pro ZIP over Lite (*Overwrite existing files*) and toggle the module OFF/ON — all API keys, settings, and chat history are preserved.

## Compatibility & Disclaimer

- **Tested Environment:** Dolibarr **22.0.3** with **PHP 8.5**. Built with standard Dolibarr APIs (likely compatible with Dolibarr 20+ / PHP 8.1+, but older versions are not officially tested). Please test with free **DoliMate Lite** first.
- **Privacy (BYOK):** DoliMate connects directly from your Dolibarr server to your chosen AI provider. Red Lab Garage Oy never processes, stores, or accesses your ERP data.
- **License & Liability (GPLv3+):** Provided **"AS IS"**, without warranty of any kind. AI models can make mistakes; the user is solely responsible for reviewing all AI-generated drafts, accounting suggestions, validations, and outgoing emails.
- **Updates & Support:** One-time purchase covers the `v1.x` release series. Best-effort email support for Pro: `software@redlabgarage.fi`.

---

Developed by **Red Lab Garage Oy** · [Visit DoliMate Website](https://redlabgarage-software.github.io/DoliMate/)
