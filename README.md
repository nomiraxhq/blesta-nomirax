<p align="left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/nomirax-logo-white.png">
    <img src=".github/nomirax-logo-dark.png" alt="NomiraX" height="44">
  </picture>
</p>

# blesta-nomirax

**NomiraX integration for Blesta.** Your customers keep opening and answering support tickets in your Blesta client area (Support Manager); your agents answer them from [NomiraX](https://nomirax.com).

> **Status: 0.1.0, in testing.** The plugin is complete but has not yet been run on a live Blesta. There is no release yet; install it on a test Blesta first. See *To verify on a test install* below.

## How it works

- When a customer opens a ticket or replies in Blesta (client area or e-mail), the ticket appears in NomiraX within a few minutes.
- When an agent replies in NomiraX, the reply is added to the Blesta ticket as a staff reply under **the agent's own Blesta staff account** (through Support Manager's own model, in a transaction), and Blesta e-mails the customer.
- The service the customer picked for the ticket (package, label, status) is sent along and shown in NomiraX next to the ticket number.
- Closing and reopening stay in step both ways; a department change moves the ticket to the mapped NomiraX queue; a ticket moved to the trash in Blesta is closed (not deleted) in NomiraX.

The plugin works **only with an API key issued in NomiraX** (Integrations / Blesta). Every call in both directions is signed with it (HMAC-SHA256 over `{timestamp}.{body}`); the key is stored with Blesta's own encryption.

## Requirements

- Blesta 5.12 or later (Support Manager events), PHP 7.4 or later (Blesta 6: PHP 8.2+), the cURL extension
- The Support Manager plugin installed
- Blesta's cron running (the plugin's task runs every 5 minutes)
- Blesta reachable over **https** from NomiraX (replies are posted to `{your Blesta}/plugin/nomirax/webhook/index/`)
- A NomiraX account (every plan, from Starter)

## Installation

1. **NomiraX:** open *Integrations / Blesta*, connect your panel, and copy the **NomiraX address** and the **API key** (it starts with `nxp_` and is shown once).
2. **Blesta:** upload the `plugins/nomirax` folder to `plugins/nomirax` in your Blesta installation.
3. *Settings / Company / Plugins / Available*: install **NomiraX**, and give your staff group the *NomiraX* permission.
4. *Tools / NomiraX*: enter the NomiraX address and API key (optionally the department IDs to send), **Save**, then **Test connection**. NomiraX receives your staff list, departments and the plugin's address.
5. **NomiraX:** on the integration's *Staff* tab map each Blesta staff member to their NomiraX agent (same e-mail addresses match automatically), and map departments to queues.

## To verify on a test install

Support Manager's source is not public; these points come from its documented method signatures and Blesta's own webhooks plugin. Check them once on a test install:

- whether `addReply` already e-mails the customer (the plugin calls `sendEmail` once after the reply; if the customer gets two e-mails, remove that call);
- the format Support Manager accepts for files added from code (if refused, the reply is posted without the files and says so);
- the public route `/plugin/nomirax/webhook/index/` accepting a JSON POST without a login or CSRF token;
- the service fields used for the label (`package->name` / `package->names`, `name`, `status`).

## What the plugin stores

Three tables, created on install and kept on uninstall: `nomirax_outbox`, `nomirax_sent`, `nomirax_deliveries`; settings and status notes as company settings (`nomirax_*`).

---

## Türkçe

**Blesta için NomiraX entegrasyonu.** Müşterileriniz destek taleplerini Blesta müşteri panelinden açmaya ve yanıtlamaya devam eder; temsilcileriniz [NomiraX](https://nomirax.com) üzerinden yanıtlar. Yanıt Blesta'da temsilcinin kendi personel hesabıyla yazılır; müşterinin talep için seçtiği hizmet de NomiraX'e gelir.

> **Durum: 0.1.0, test aşamasında.** Önce bir test Blesta'sına kurun.

### Kurulum

1. **NomiraX:** *Entegrasyonlar / Blesta*'yı açın, panelinizi bağlayın; NomiraX adresini ve API anahtarını (`nxp_`) kopyalayın.
2. **Blesta:** `plugins/nomirax` klasörünü yükleyin, *Ayarlar / Şirket / Eklentiler*'den kurun.
3. *Araçlar / NomiraX*: adresi ve anahtarı girip kaydedin, **Test connection**'a basın.
4. NomiraX'te personel ve departman eşlemelerini yapın.

## License

[MIT](LICENSE)
