# Alasoft website (HTML, CSS, JavaScript)

The complete alasoft.co site as plain files. No build step, no framework.

```
index.html                 Home
services.html              All services
services/
  web-development.html
  app-development.html
  digital-marketing.html
  customer-support.html
industries.html
about.html
how-we-work.html
global-offices.html
contact.html               Contact form (#enquiry)
pk/                        Pakistan (https://alasoft.co/pk)
id/                        Indonesia (https://alasoft.co/id)
ae/                        United Arab Emirates (https://alasoft.co/ae)
az/                        Azerbaijan (https://alasoft.co/az)
                           Each folder has index.html plus web-development.html,
                           app-development.html, digital-marketing.html,
                           and customer-support.html
404.html                   Page not found

css/styles.css             All styles
js/site.js                 Menus, animations, services picker, office map, back to top
fonts/                     Self-hosted fonts (Manrope, DM Sans, IBM Plex Mono, Instrument Serif)
images/                    Dubai skyline, office map, logo, social share image
api/contact.php            Sends enquiries to support@alasoft.co
api/config.example.php     Settings template for the form
.htaccess                  Apache settings: https, old URL redirects, caching, 404 page
sitemap.xml, robots.txt, favicon.svg
```

## Publish on alasoft.co

### Shared hosting or cPanel (Apache + PHP)

1. Upload everything inside this folder (including the hidden `.htaccess` files) to `public_html` for alasoft.co.
2. In `api/`, copy `config.example.php` to `config.php`. Leave `RESEND_API_KEY` empty to use cPanel `mail()`, or paste a Resend key.
3. Make sure PHP 8 or newer is selected in cPanel (MultiPHP Manager).
4. Make sure the site has an SSL certificate (cPanel: SSL/TLS Status, or AutoSSL).
5. Open https://alasoft.co/contact.html and send one test enquiry. Check it arrives at support@alasoft.co.
6. Submit `https://alasoft.co/sitemap.xml` in Google Search Console.

### Nginx + PHP-FPM

Upload the same files. `.htaccess` is ignored; add the equivalent rules:

```nginx
error_page 404 /404.html;
location / { try_files $uri $uri.html $uri/ =404; }
location ~ ^/api/(config|config\.example)\.php$ { deny all; }
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/php-fpm.sock; }
```

### Hosts without PHP (Netlify, Cloudflare Pages, GitHub Pages)

The pages work as they are, but `api/contact.php` will not run. Use the full project (`alasoft-site`) instead, which includes ready contact functions for Netlify and Cloudflare, or point the form at another endpoint by changing `action="api/contact.php"` on the form in `contact.html`.

## Form email settings

`api/config.php` (or environment variables with the same names, which win):

| Setting | What it does |
| --- | --- |
| `RESEND_API_KEY` | Recommended. Sends through Resend (resend.com) after you verify alasoft.co there. Leave empty to use the server's own `mail()` |
| `CONTACT_TO` | Inbox for enquiries. Default `support@alasoft.co` |
| `CONTACT_FROM` | Sender name and address. Default `Alasoft website <website@alasoft.co>`. Must be on alasoft.co |

The server's own `mail()` works on most cPanel hosts with no setup, but those emails land in spam more often. Resend with alasoft.co verified (SPF and DKIM records added in DNS) is the reliable option.

Hitting Reply on an enquiry email goes straight to the visitor.

## What the form does

* The form on `contact.html` posts to `api/contact.php`. No JavaScript is required.
* `contact.php` checks name, work email, service, and project details (10 to 5000 characters).
* Spam protection: hidden honeypot field, link limit, 5 enquiries per visitor per 10 minutes.
* If sending fails the visitor sees a message with support@alasoft.co and can go back to the form.
* After a successful send, PHP shows a confirmation page with the reference number.

## Editing

Text lives directly in each `.html` file. Shared parts (header, footer) are repeated in every page, so change them in all files (search and replace across the folder). Colours and fonts are CSS variables at the top of `css/styles.css` (`--navy`, `--teal`, `--off` and so on).
