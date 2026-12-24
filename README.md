# Telegram Support Ticket Bot

A single-file PHP talk with admin bot. Every user ticket gets its own forum topic in the designated support group.

[@untoldhackerbot](https://t.me/untoldhackerbot) works on the same logic.

It runs in a simple PHP environment, including shared, storage or domain hosting where you only have a file manager (cPanel, DirectAdmin, hPanel or similar).

## Features

### One-click setup
Set the webhook to: https://domain/?/index.php?token=BOT_TOKEN

### Set the support group in the code
Hardcoded group ID.

### User welcome
`/start` explains how to get support.

### Automatic ticket topics
The first message opens a numbered ticket in its own topic.

<img width="244" height="303" alt="image" src="https://github.com/user-attachments/assets/5327dac7-f991-4c3b-a4e2-3d91f7221d94" />


### Two-way messages and files
Text, photos, videos, documents, voice notes and stickers are relayed both ways.

<img width="550" height="632" alt="image" src="https://github.com/user-attachments/assets/c681adc1-11c6-45cb-ad70-cf1b07d58273" />


### Close a ticket
Use `/close` in the private chat (user) or inside the topic (admin).

<img width="480" height="188" alt="image" src="https://github.com/user-attachments/assets/2873a6c5-e3e4-4506-82f0-d3c4a2fa827c" />


### List open tickets

<img width="478" height="167" alt="image" src="https://github.com/user-attachments/assets/ed85a82f-e9f8-4cc4-87c4-a7f2a4cdd1e8" />


### Delete a ticket
`/del ID` removes the ticket and its topic.

<img width="530" height="106" alt="image" src="https://github.com/user-attachments/assets/5c27a44f-995b-4ab6-9a04-aba8b78f5002" />


### Admin panel
<img width="491" height="227" alt="image" src="https://github.com/user-attachments/assets/139b036e-4ee8-4182-99ae-943163f88743" />


## Requirements

- PHP 7.4 or newer with the **cURL extension**
- A domain with **valid HTTPS**
- A **writable** folder

## Installation

1. Create a bot with [@BotFather](https://t.me/BotFather) and copy its token.
2. Get your numeric Telegram user ID (from [@userinfobot](https://t.me/userinfobot)) and write it in the code.
3. Upload `index.php` to a folder such as `public_html/support/` using your file manager.
4. Open this URL once in a browser:

   ```
   https://<domain>/<your-folder>/index.php?token=<BOT_TOKEN>
   ```

5. Send `/start` to your bot.
6. Create a group and enable **Topics**.
7. Add the bot as an admin with adequate permission.

To run it locally, `php -S localhost:8000` serves the file, but Telegram needs a public HTTPS address (use a tunnel e.g. cloudflared or ngrok).

## Commands

| Command | Who | Where |
|---|---|---|
| `/start`, `/help` | Everyone | Private chat |
| `/close` | User | Private chat |
| `/close` | Admin | Ticket topic |
| `/setGroup` | Admin | Support group |
| `/tickets` | Admin | Private chat or group |
| `/del ID` | Admin | Private chat or group |


## License

MIT, see [LICENSE](LICENSE).
