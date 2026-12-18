# WhatsApp message templates

Recommended templates for every WHMCS event the gateway can notify about. They are written to be informative: each one says what happened, gives the key figures, explains what it means for the customer, tells them exactly what to do next, and offers help by replying on WhatsApp.

Source of truth: `central/resources/templates/whatsapp-library.json`. This page is generated from it, and `central/tests/Feature/TemplateLibraryTest.php` checks every template against Meta's rules and against the fields the WHMCS addon actually sends.

*Developed by Slyker Tech Web Services — https://slykertech.net*

## How to use them

**The quick way:** in the dashboard, open **Settings > Templates** and click **Submit recommended to Meta**. It sends every template below that your account doesn't have yet, with its header, footer and sample values, then syncs them back. They show as PENDING until Meta approves them.

**By hand**, if you prefer or want to change the wording first:

1. In **WhatsApp Manager > Message templates**, create each template below with the exact **name**, **category** (Utility) and **language** (English US).
2. Add the **header** (Text), paste the **body**, and add the **footer**. Enter the sample value shown for each variable; Meta requires one per variable.
3. Submit. Review usually takes minutes and can take up to 24 hours.
4. In the dashboard, open **Settings > Templates** and click **Sync from Meta now**.
5. Open **Settings > Rules**, pick the installation, edit each event, choose its template and save. The variable mapping is filled in for you from this library; check it, then save the rule and tick **Enabled**.

## Rules these templates follow (Meta, read 2026-12-17)

- Body at most 1,024 characters; header and footer at most 60; the footer has no variables.
- The body never starts or ends with a variable, variables are numbered {{1}}, {{2}}… in order, and each template has plenty of fixed text per variable.
- Utility templates must not promote, upsell or push renewals, or Meta re-classes them as Marketing.
- Only fields that are always present are used. If a variable's field is empty when an event arrives, the gateway skips the message instead of sending a broken one, so optional fields (payment reference, service domain) are left out.
- No links: the two WHMCS installations share one number but have different client-area addresses, so the templates point customers to their client area by menu path instead.
- No brand name: which name the shared number shows is still open (Q-9 in ARCHITECTURE.md). Once decided, the brand can be added to the fixed text, or the templates can be created once per installation.

## Templates

| Event | Template name |
|---|---|
| `invoice.created` | [`invoice_created`](#invoice_created) |
| `invoice.reminder` | [`invoice_payment_reminder`](#invoice_payment_reminder) |
| `invoice.overdue` | [`invoice_overdue_notice`](#invoice_overdue_notice) |
| `invoice.paid` | [`invoice_payment_received`](#invoice_payment_received) |
| `payment.failed` | [`invoice_payment_failed`](#invoice_payment_failed) |
| `service.activated` | [`service_activated_notice`](#service_activated_notice) |
| `service.suspended` | [`service_suspended_notice`](#service_suspended_notice) |
| `service.unsuspended` | [`service_reactivated_notice`](#service_reactivated_notice) |
| `service.terminated` | [`service_terminated_notice`](#service_terminated_notice) |
| `domain.registered` | [`domain_registered_notice`](#domain_registered_notice) |
| `domain.renewed` | [`domain_renewed_notice`](#domain_renewed_notice) |
| `domain.expiry_reminder` | [`domain_expiry_notice`](#domain_expiry_notice) |
| `ticket.replied` | [`ticket_reply_notice`](#ticket_reply_notice) |
| `client.created` | [`account_created_notice`](#account_created_notice) |

### invoice_created

- **Event:** `invoice.created`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** New invoice issued
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

A new invoice has been issued on your account.

*Invoice:* {{2}}
*Amount due:* {{3}}
*Due date:* {{4}}

You can view the full breakdown and pay securely by signing in to your client area and opening Billing > My Invoices. Paying before the due date keeps your services running without interruption.

If you have already paid or have a question about this invoice, reply to this message and our team will help.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Invoice number (`invoice.number`) | INV-1042 |
| `{{3}}` | Invoice total (formatted, e.g. $25.00) (`invoice.total`) | $25.00 |
| `{{4}}` | Invoice due date (`invoice.due_date`) | 2026-12-31 |

### invoice_payment_reminder

- **Event:** `invoice.reminder`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Payment reminder
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

This is a reminder that invoice {{2}} is due soon.

*Amount due:* {{3}}
*Due date:* {{4}}

To avoid any interruption, please pay before the due date from your client area under Billing > My Invoices. If you pay automatically by card or debit order, you do not need to do anything.

Already paid? Please ignore this message, or reply with your payment reference and we will match it for you.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Invoice number (`invoice.number`) | INV-1042 |
| `{{3}}` | Invoice balance due (formatted) (`invoice.balance`) | $25.00 |
| `{{4}}` | Invoice due date (`invoice.due_date`) | 2026-12-31 |

### invoice_overdue_notice

- **Event:** `invoice.overdue`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Invoice overdue
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Invoice {{2}} is now overdue and we have not yet received payment.

*Outstanding balance:* {{3}}
*Original due date:* {{4}}

Please pay as soon as possible from your client area under Billing > My Invoices. Services linked to an overdue invoice may be suspended automatically, which can take websites and email offline.

If you are having trouble paying or believe this is a mistake, reply to this message and we will work it out with you.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Invoice number (`invoice.number`) | INV-1042 |
| `{{3}}` | Invoice balance due (formatted) (`invoice.balance`) | $25.00 |
| `{{4}}` | Invoice due date (`invoice.due_date`) | 2026-12-31 |

### invoice_payment_received

- **Event:** `invoice.paid`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Payment received
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Thank you. We have received your payment and invoice {{2}} is now marked as paid.

*Invoice total:* {{3}}

No further action is needed. A copy of the paid invoice is available in your client area under Billing > My Invoices, and any services on hold for this invoice are released automatically.

If anything about this payment looks wrong, reply to this message and we will look into it.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Invoice number (`invoice.number`) | INV-1042 |
| `{{3}}` | Invoice total (formatted, e.g. $25.00) (`invoice.total`) | $25.00 |

### invoice_payment_failed

- **Event:** `payment.failed`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Payment unsuccessful
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

We tried to collect payment for invoice {{2}}, but the payment did not go through.

*Amount outstanding:* {{3}}
*Due date:* {{4}}

This can happen when a card has expired, the available balance was too low or the bank declined the charge. Please sign in to your client area, open the invoice and pay with another method, or update your saved payment details.

Your services stay active for now, but they may be suspended if the invoice is still unpaid after the due date. Reply here if you need help.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Invoice number (`invoice.number`) | INV-1042 |
| `{{3}}` | Invoice balance due (formatted) (`invoice.balance`) | $25.00 |
| `{{4}}` | Invoice due date (`invoice.due_date`) | 2026-12-31 |

### service_activated_notice

- **Event:** `service.activated`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Your service is active
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your new service is now active and ready to use.

*Product:* {{2}}
*Next due date:* {{3}}

Your login details and setup instructions have been sent to your email address. You can manage the service at any time from your client area under Services > My Services.

Need help getting started? Reply to this message and our support team will assist you.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Product / service name (`service.product_name`) | Starter Hosting |
| `{{3}}` | Service next due date (`service.next_due_date`) | 2027-01-15 |

### service_suspended_notice

- **Event:** `service.suspended`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Service suspended
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your service {{2}} has been suspended.

Suspensions usually happen when an invoice is overdue. While the service is suspended, websites, email and other features on it are unavailable.

To restore it, sign in to your client area and pay any outstanding invoices. The service is normally reactivated automatically within a few minutes of payment.

If you think this is a mistake or need more time to pay, reply to this message and our team will help.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Product / service name (`service.product_name`) | Starter Hosting |

### service_reactivated_notice

- **Event:** `service.unsuspended`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Service reactivated
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your service {{2}} has been reactivated and is available again.

Websites, email and other features should be back online within a few minutes. If something still does not work after 15 minutes, clear your browser cache or restart your email app.

Thank you for settling your account. Reply to this message if you notice any problems.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Product / service name (`service.product_name`) | Starter Hosting |

### service_terminated_notice

- **Event:** `service.terminated`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Service terminated
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your service {{2}} has been terminated. Files, databases and email stored on it may no longer be recoverable.

This normally follows a cancellation request or a long period of non-payment. If you asked for the cancellation, no further action is needed.

If you did not expect this or want to set the service up again, reply to this message and our team will explain your options.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Product / service name (`service.product_name`) | Starter Hosting |

### domain_registered_notice

- **Event:** `domain.registered`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Domain registered
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your domain {{2}} has been registered successfully.

*Expiry date:* {{3}}

It can take up to 24 hours for the domain to work everywhere while DNS updates around the internet. You can manage nameservers, DNS records and contact details from your client area under Domains > My Domains.

Reply to this message if you need help pointing the domain to your website or email.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Domain name (`domain.name`) | example.com |
| `{{3}}` | Domain expiry date (`domain.expiry_date`) | 2027-01-15 |

### domain_renewed_notice

- **Event:** `domain.renewed`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Domain renewed
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your domain {{2}} has been renewed successfully.

*New expiry date:* {{3}}

Your website and email on this domain continue without interruption. You can view the renewal invoice and manage the domain from your client area under Domains > My Domains.

Thank you. Reply to this message if you have any questions.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Domain name (`domain.name`) | example.com |
| `{{3}}` | Domain expiry date (`domain.expiry_date`) | 2027-01-15 |

### domain_expiry_notice

- **Event:** `domain.expiry_reminder`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Domain expiry notice
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your domain {{2}} is due to expire on {{3}}.

If it expires, the website and email addresses that use this domain will stop working, and after the registry grace period the domain may become available for others to register.

You can check the renewal status and the auto-renew setting from your client area under Domains > My Domains.

Reply to this message if you have any questions about this domain.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Domain name (`domain.name`) | example.com |
| `{{3}}` | Domain expiry date (`domain.expiry_date`) | 2027-01-15 |

> **Note:** Meta's categorization page classes renewal reminders as MARKETING even when requested, so this may be approved as MARKETING (paid at the marketing rate, subject to marketing opt-outs). The wording is kept factual and non-persuasive.

### ticket_reply_notice

- **Event:** `ticket.replied`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** New reply on your ticket
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Our support team has replied to your ticket.

*Ticket:* {{2}}
*Subject:* {{3}}
*Department:* {{4}}

Please sign in to your client area and open Support > Tickets to read the full reply and respond. For your security, the reply itself is not included in this message.

You can also reply here on WhatsApp to tell us whether your issue is resolved.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |
| `{{2}}` | Ticket number (`ticket.tid`) | ABC-123456 |
| `{{3}}` | Ticket subject (`ticket.subject`) | Email not working |
| `{{4}}` | Support department (`ticket.department`) | Support |

### account_created_notice

- **Event:** `client.created`
- **Category:** Utility · **Language:** English (US) `en_US`
- **Header (text):** Your account is ready
- **Footer:** Reply STOP to opt out of WhatsApp updates

**Body:**

```text
Hello {{1}},

Your client account has been created and is linked to this WhatsApp number.

You will receive important account updates here, such as new invoices, payment confirmations, service status changes and replies to your support tickets. Your client area login details have been sent to your email address.

To stop WhatsApp updates at any time, reply STOP. Reply to this message if you need any help.
```

| Variable | Filled with | Sample value |
|---|---|---|
| `{{1}}` | Client first name (`client.first_name`) | Jane |

> **Note:** Meta may class welcome-style messages as MARKETING ([VERIFY] in ARCHITECTURE.md §17). This one is written as an account confirmation with no promotion.
