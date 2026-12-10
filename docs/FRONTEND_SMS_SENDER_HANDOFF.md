# Frontend Handoff: SMS Gateway Updates & Sender ID Handling

## Executive Summary

Recent backend updates have hardened SMS delivery, cURL timeout resilience, credit protection, and Sender ID resolution. No breaking API changes were introduced. This document outlines the backend updates and provides guidance for the frontend team regarding `sendername` payload parameters.

---

## 1. Backend Hardening Summary

| Area | Update Description | Impact |
|---|---|---|
| **Ambiguous send handling** | Do not replay SMS POSTs after HTTP 408/5xx or after request bytes were uploaded and the response was lost. Safe pre-upload connection failures may still retry. UniSMS 429s return immediately instead of sleeping in the request. | Avoids long inline retry chains and duplicate messages when the provider may already have accepted a send. The UI still needs to treat timeouts/5xx as unconfirmed outcomes. |
| **Provider diagnostics** | A send failure now records a request-correlated log event; full DNS/TCP/HTTP probes stay in the scheduled health check. | Prevents diagnostics probes from adding multiple seconds (potentially tens of seconds) to an SMS request. |
| **GHL balance/alerts** | Balance synchronization and low-balance checks are queued per subaccount and processed by a scheduled worker. | GHL latency is removed from the pre-send path; balance fields and alerts become eventually consistent. |
| **Credit refunds** | Refunds are idempotent and apply only to a confirmed provider request rejection (HTTP 4xx, excluding HTTP 408). | No automatic refund for ambiguous timeouts, provider HTTP 5xx responses, or terminal delivery failures. |
| **Request diagnostics** | The backend emits request IDs and separate timings for sender resolution, billing, provider send, refund, and message persistence. | Cloud logs can correlate the request and identify which stage consumed time. |
| **Approved Sender ID Priority** | Updated `SenderResolver.php` resolution logic. | Subaccounts with an approved Sender ID (e.g. `JNKRENTAL`) now reliably route using their approved sender ID without requiring legacy whitelist fallbacks. |

---

## 2. Frontend Integration Guidance (`sendername` Parameter)

### Status Update & Resolved Behavior
> [!NOTE]
> **Update (Backend Fix Deployed `f2f7a14`):** The backend `SenderResolver` has been updated so that default `sendername: "NOLASMSPro"` payload parameters no longer override a subaccount's active approved Sender ID (`approved_sender_id`). The backend now automatically uses the approved Sender ID (`JNKRENTAL`) for all subaccount sends regardless of payload defaults. Frontend code changes are **optional / informational only**.

### Recommendations for Frontend Developers (Optional Clean-up)

#### Option A: Omit or send `null` for `sendername` (Recommended)
When building payload objects for manual SMS sends, omit `sendername` or set it to `null`/empty string if the user has not explicitly selected a custom sender. The backend will automatically resolve and apply the subaccount's active approved Sender ID (`approved_sender_id`).

```json
// Recommended Payload (Manual Send)
{
  "locationId": "Is3CjRqD4xzqonUZI0Eo",
  "phone": "09938905125",
  "message": "Hello Testing"
  // sendername omitted -> Backend auto-resolves to 'JNKRENTAL'
}
```

#### Option B: Pass Active Approved Sender ID
If the UI includes a Sender ID selector/dropdown, ensure the default selected value is dynamically set to the subaccount's active `approved_sender_id` (retrieved from account/integration settings) rather than defaulting to hardcoded `"NOLASMSPro"`.

```json
// Alternative Payload with Explicit Active Sender
{
  "locationId": "Is3CjRqD4xzqonUZI0Eo",
  "phone": "09938905125",
  "message": "Hello Testing",
  "sendername": "JNKRENTAL"
}
```

---

## 3. Status Badges & Error Handling

- **Timeout / HTTP 5xx:** The provider may have accepted the SMS without returning confirmation. Show the provider diagnostic and do not automatically replay the message.
- **HTTP 4xx rejection:** These are definitive request rejections (except HTTP 408) and are eligible for an idempotent credit refund.
- **Credit Balance:** Ambiguous outcomes are not automatically refunded; reconcile them against provider records before retrying or adjusting credits.

---

## 4. Verification Checklist for Frontend Team

- [ ] Verify manual SMS composer does not hardcode `sendername: "NOLASMSPro"`.
- [ ] Confirm subaccount active Sender ID (e.g., `JNKRENTAL`) displays correctly in sender configuration dropdowns.
- [ ] Verify request IDs and stage timings in Cloud Logging after a monitored send.
- [ ] Confirm the GHL balance sync scheduler is installed and Firestore indexes are deployed before relying on eventual balance/alert updates.
