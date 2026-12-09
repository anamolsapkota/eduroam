# Eduroam

This repository contains the codebase for an Eduroam authentication system. Eduroam allows students, researchers, and staff from participating institutions to access the internet securely when visiting other participating institutions.

## Installation

To install and configure the Eduroam system, follow these steps.

**Quick setup:** after cloning (step 1), run `php scripts/setup.php` from the eduroam folder. It writes `db.php` (using Polaris's database settings) and `includes/config.php` if missing, creates the tables, asks for every email setting including the From address, and can send a test email. Re-run it any time to change email settings (Enter keeps the current value); it never overwrites an existing db.php or config.php. The manual steps below do the same by hand.

1. Clone this repository:
    ```
    git clone https://github.com/anamolsapkota/eduroam.git
    ```

2. Copy `db.example.php` to `db.php` and point it at the same database as Polaris. Copy the host, name, user and password from `RAD_DB_*` in `polaris/includes/config.php`. Eduroam reads its settings, including SMTP, from Polaris's `rmsettings` table, so a different database means no email.
    ```
    cp db.example.php db.php
    ```

3. Copy `config.example.php` to `config.php` and set `$site_baseurl` and `$allowed_domains` for this institution. Nothing else needs editing.
    ```
    cp includes/config.example.php includes/config.php
    ```

4. Run the initialization script:
    Visit `https://yoursite.edu.np/eduroam/includes/init.php` in your browser.

5. Set up email: open Admin, Settings, fill in the SMTP fields and From Email Address (with Gmail use the SMTP username), save, then send a test email. If it fails, the error names the missing setting. Credential emails can go to any address; only public requests (request.php) check the username's domain.

6. Set up the cron job for monitoring data collection (required for the Monitoring/Graphs page):
    ```
    */10 * * * * /usr/bin/php /var/www/yoursite/eduroam/scripts/collect_radius_auth_stats.php >/dev/null 2>&1
    ```
    This collects FreeRADIUS authentication stats every 10 minutes and stores them as CSV samples for the monitoring charts.

7. Set up the daily cron job for Google Drive log backup (optional, configure via Settings page first):
    ```
    55 23 * * * /usr/bin/php /var/www/yoursite/eduroam/scripts/backup_radius_log.php >/dev/null 2>&1
    ```
    This uploads the day's radius log to Google Drive via rclone at 23:55 each night.

## Updating

`db.php` and `includes/config.php` are not tracked, so `git pull` never changes them. After pulling, compare `includes/config.php` with the template and copy over any new lines:
```
git pull && diff includes/config.example.php includes/config.php
```

## Usage

Once the installation and configuration are complete, you can use the following URLs:

- **Eduroam Request Page:**  
  `https://yoursite.edu.np/eduroam/request.php`

- **Admin Dashboard:**  
  `https://yoursite.edu.np/eduroam/admin/`

- **Forgot Password:**  
  `https://yoursite.edu.np/eduroam/forgotpass.php`

## Contributing

Contributions are welcome! If you find any issues or have suggestions for improvements, please open an issue or submit a pull request.

## License

This project is licensed under the [MIT License](LICENSE).
