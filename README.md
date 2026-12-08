<p align="left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/nomirax-logo-white.png">
    <img src=".github/nomirax-logo-dark.png" alt="NomiraX" height="44">
  </picture>
</p>

# blesta-nomirax

**NomiraX integration for Blesta.** Your customers keep opening and answering support tickets in your Blesta client area; your agents answer them from [NomiraX](https://nomirax.com).

> **Status: in development.** There is no release yet. Watch this repository to hear when the first version is out.

## How it works

- A customer opens a ticket or replies in Blesta → the ticket appears in NomiraX within seconds.
- An agent replies in NomiraX → the reply is added to the Blesta ticket as a staff reply under the agent's own Blesta staff account, and Blesta sends its usual e-mail to the customer.
- Status, department and priority changes stay in step both ways.

The connector is a plugin that runs inside your Blesta. Calls between Blesta and NomiraX are signed (HMAC-SHA256) and retried when either side is unreachable. Your Blesta admin credentials never leave your server.

## Requirements

- Blesta 5.12 or later
- A NomiraX account (every plan, from Starter) with the Blesta integration connected

## Installation

Installation steps will be published with the first release.

---

## Türkçe

**Blesta için NomiraX entegrasyonu.** Müşterileriniz destek taleplerini Blesta müşteri panelinden açmaya ve yanıtlamaya devam eder; temsilcileriniz [NomiraX](https://nomirax.com) üzerinden yanıt verir.

> **Durum: geliştiriliyor.** Henüz sürüm yok.

- Müşteri Blesta'de talep açar ya da yanıtlar → talep saniyeler içinde NomiraX'te görünür.
- Temsilci NomiraX'te yanıtlar → yanıt, temsilcinin kendi Blesta personel hesabıyla talebe eklenir ve Blesta müşteriye her zamanki e-postasını gönderir.
- Durum, departman ve öncelik değişiklikleri iki yönde de eşitlenir.

Desteklenen sürümler: 5.12+ / 6.x. Tüm NomiraX paketlerinde (Starter'dan itibaren) kullanılabilir.

## License

[MIT](LICENSE)
