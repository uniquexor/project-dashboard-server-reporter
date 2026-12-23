# Project Dashboard Server Reporter

Standalone server inventory collector for PHP CLI 8.1+ with cURL and proc_open. Managed installations use the signed release catalog from [Server Updater](https://github.com/uniquexor/project-dashboard-server-updater). Reading this repository requires no GitHub credentials.

Use an unprivileged service account with a trusted PATH. Keep the token, state and inventory output outside the checkout and web root. The dashboard enrollment wizard provides the HTTPS submission URL and token. Save them as a private JSON object with fields `url` and `token`.

```sh
php bin/server-reporter.php preview
php bin/server-reporter.php test /etc/dashboard-inventory.json
php bin/server-reporter.php send /etc/dashboard-inventory.json
php bin/server-reporter.php auto /etc/dashboard-inventory.json /var/lib/dashboard-inventory
```

Preview prints local inventory. Test validates a report without storing it. Send submits it immediately. Auto uses the service account's private writable directory to check for changes and avoid redundant submissions. Use a single scheduler per server.

For releases, tag the exact script version advertised by the reporter. Publish the reviewed commit through the signed updater catalog. In the dashboard, run `composer update uniquexor/project-dashboard-server-reporter` and commit the lock file. The wizard and manual download use the installed package directly.
