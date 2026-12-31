# Chat inbox retention

Resolved chats stay active in the centralized Seekmodo inbox until staff archive them there (or the auto-archive cron runs). Soft-archive only sets `archived_at` in the store database — transcripts are not deleted and remain searchable in the Seekmodo inbox's archived view.

## Auto-archive (recommended)

1. Install / upgrade **Seekmodo AI Chatbot** so the config key `SEEKMODO_AI_CHATBOT_AUTO_ARCHIVE_RESOLVED_DAYS` is seeded (**default `30`**).
2. Confirm the value under Tools → Seekmodo AI Chatbot → **Chat Archive** (`0` disables).
3. Add a **daily** cron job:

```bash
php zc_plugins/SeekmodoAiChatbot/v1.1.15/tools/auto_archive_chats.php \
  --catalog=/path/to/catalog \
  --host=www.example.com
```

Only chats with status `resolved`, `archived_at IS NULL`, and `COALESCE(resolved_at, date_updated)` older than the configured days are archived (up to 500 per run).

Also add the inbound-mail cron (every 1–5 minutes) and optionally the post-chat analysis nightly job. Full install table and crontab examples: plugin root `README.md` → **Cron jobs (required after install)**.

Staff chat, assignment, reply, archive, and ticket work happens in the centralized Seekmodo inbox at <https://admin.seekmodo.com/inbox>. The store no longer ships local Chats or Tickets admin consoles.

## Signed inbox API retry rule

Every accepted inbox signature is single-use, including signatures on read-only actions. A byte-identical signed request repeated with the same timestamp is indistinguishable from a captured replay and is rejected with `replay_detected`; this is deliberate. A legitimate retry in a later second signs a different timestamp and is accepted. If a first-party caller must intentionally repeat an idempotent read within the same second, it must make the signed body unique (for example with an ignored nonce field) rather than bypassing the replay cache.
