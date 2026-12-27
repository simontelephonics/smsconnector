# Two-way SMS with DIDWW

Use **HTTP OUT** to send texts from FreePBX and **HTTP IN** to receive replies.
The two directions require separate configuration. This provider supports text
SMS only. It rejects MMS and does not process delivery reports.

## Before you start

- Install or upgrade SMS Connector through **Admin → Module Admin** using a
  package that includes the DIDWW provider (module version **16.0.19** in this
  change). The 16.0.18 package in the README does not include it. Check that
  **DIDWW** appears in **Connectivity → SMS Connector → Provider Settings**.
- Confirm that the number (DID) can send **and receive** SMS. If you are unsure,
  ask DIDWW Support via live chat whether inbound SMS needs separate activation
  for this DID. Assigning a trunk and successfully sending a text do not prove
  inbound service is active. After activation, test with a **new** message.
- Follow the [general HTTPS requirements](../README.md#general-requirements).
  Set **Advanced Settings → FreePBX Web Address** (`AMPWEBADDRESS`) to the
  public hostname used for the webhook.
- For inbound SMS, the PBX database user must be able to see that
  `smsconnector_didww_receipts`, `sms_messages` and any alternate message
  table used by SMS Plus run on InnoDB. See [storage checks](#storage-checks).

## 1. Configure sending

In DIDWW, create an [HTTP OUT trunk](https://doc.didww.com/sms/sms-trunks/http-out/http-out-trunk.html).
Allow the DID as a sender. If you restrict **Allowed IP addresses**, include
the public address from which the PBX sends requests. Do not put the inbound
webhook in the OUT trunk's delivery report field.

In **SMS Connector → Provider Settings → DIDWW**, fill in these fields:

| FreePBX field | Value |
| --- | --- |
| HTTP OUT username | Username generated for the OUT trunk, not your DIDWW account login |
| HTTP OUT password | Password for the same OUT trunk |
| HTTP IN token | A separate random secret you generate and share only with the IN trunk |

Save the settings. Copy the **Webhook Provider** URL for step 3.

## 2. Assign the number in FreePBX

In **SMS Connector**, add the DID, select **DIDWW**, assign the intended
FreePBX user(s), and save. Use international format with a leading `+` and
country code, for example `+12025550123`. Do not add a second copy without the
`+`: ambiguous routes are rejected. Use full international format for
recipients too, since an unprefixed ten-digit number can be treated as North
American.

## 3. Configure replies in DIDWW

Create an [HTTP IN trunk](https://doc.didww.com/sms/sms-trunks/http-in/http-in-trunk-settings-reference.html)
with these settings:

| DIDWW field | Value |
| --- | --- |
| HTTP Method | `POST` |
| Request URL | The URL copied in step 1, e.g. `https://pbx.example.org/smsconn/provider.php?provider=didww` |
| Validate HTTPS Certificate | On |
| Follow redirect | Off |
| Headers | Add `X-DIDWW-Token` with the exact **HTTP IN token** from step 1. Never put it in the URL. |
| Body type | JSON (`application/json`) |

Paste this **Request body** as written. DIDWW replaces the placeholders for
each message. Keep `{SMS_UUID}` even if it is not shown in the variable picker.
The Base64 field keeps quotes and line breaks in the text from breaking JSON.

```json
{
  "id": "{SMS_UUID}",
  "source": "{SMS_SRC_ADDR}",
  "destination": "{SMS_DST_ADDR}",
  "text_b64": "{SMS_TEXT_BASE64_ENCODED}"
}
```

Save the IN trunk and **assign it to the DID in DIDWW**. This is separate
from assigning a FreePBX user in step 2.

Allow requests from [DIDWW's inbound addresses](https://doc.didww.com/sms/sms-trunks/technical-data/http-specification.html)
to the webhook. A reverse proxy should expose only the required callback,
not the PBX admin interface. Preserve the query string, token header and JSON
body. Use a valid certificate and ensure the trusted web server sets PHP's
`HTTPS` to `on` or `1`. A client-supplied forwarding header alone is not enough.

## 4. Verify a conversation

1. Sign in to the assigned user's **User Control Panel (UCP)**. Select the DID
   and send a short, distinctive text to a consenting test handset.
2. Check the handset. A successful submission means DIDWW accepted the
   request, **not** that the handset received it.
3. Reply from the handset. Check that the reply appears once in the same UCP
   conversation for the assigned user.

For a separate retry test on an authorized test PBX, post the same valid
callback twice with a fresh UUID, unchanged payload and correct header. Expect
two `204` responses but only one stored message.

## Troubleshooting

**Cannot send:** For an outbound `401`, check both HTTP OUT credentials,
especially after regeneration. For other rejections check the sender,
destination and allowed IPs in the OUT trunk. If UCP reports that acceptance
is unknown, check the DIDWW outbound log **before resending** to avoid a
duplicate text.

**No incoming request:** Check inbound activation, the DID's IN trunk
assignment and DIDWW's inbound log first. Then check DNS, firewall access,
TLS and the webhook URL. If the callback reached SMS Connector, use the
returned status below. Do not post secrets or real message bodies in support
tickets.

| HTTP IN response | What to check |
| --- | --- |
| `204` | Processing completed, or this callback already completed. If the text is missing in UCP, check the selected user and conversation. |
| `400` | Check the JSON template, UUID, source, destination and Base64-encoded nonempty UTF-8 text (up to 65,536 decoded bytes). |
| `403` | Check HTTPS detection and the exact `X-DIDWW-Token` header at the PBX. |
| `404` | Check the URL, then confirm exactly one matching DID belongs to DIDWW and has a user assigned. |
| `405` / `415` | Use POST / JSON respectively. |
| `409` | The same UUID was submitted with different message details. Use a fresh UUID for each new test message. |
| `413` | Check the 128 KiB request limit and the 1,600-character storage limit after emoji conversion. |
| `503` | Check request reading, database access, storage engines and Asterisk Manager Interface (AMI) availability. |

## Storage checks

After a module upgrade, an administrator can run these read-only queries
in the FreePBX database. Expect both tables with engine `InnoDB` and
`uuid` as the receipt table's primary key. Check any alternate SMS Plus
message table separately.

```sql
SELECT TABLE_NAME, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('smsconnector_didww_receipts', 'sms_messages');

SHOW INDEX FROM smsconnector_didww_receipts WHERE Key_name = 'PRIMARY';
```

[DIDWW retries unsuccessful callbacks for up to one hour](https://doc.didww.com/sms/sms-trunks/technical-data/http-specification.html).
SMS Connector stores the message and UUID receipt together, then sends the
AMI notification. A retry can finish a pending notification without storing a
second copy. A crash after sending the event but before recording success can
repeat the notification. Receipts have no automatic expiry; monitor table
growth and do not delete pending receipts.
