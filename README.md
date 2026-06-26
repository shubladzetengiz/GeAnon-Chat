# GGanon — ანონიმური ჩატი

![მთავარი გვერდი](img/main.png)
![ოთახის ინტერფეისი](img/chat.png)

ანონიმური ჩატი 1v1 რეჟიმში. PHP + SQLite, ინსტალაცია არ სჭირდება.

## საჭირო კომპონენტები

- **Apache 2.4+** (`apt install apache2`)
- **PHP 8.0+** (`apt install php`) — მინიმუმ PHP 8.0
- **pdo_sqlite** (`apt install php-sqlite3`) — SQLite მხარდაჭერა PHP-ში
- **mod_rewrite** — ჩართული Apache-ში (`a2enmod rewrite`)

## ინსტალაცია Apache2-ზე

### 1. დააკოპირეთ ფაილები

```bash
cp -r GGanon/chat2 /var/www/anonchat
```

### 2. უფლებები

SQLite ბაზა იქმნება ავტომატურად, მაგრამ Apache-ს უნდა ჰქონდეს ჩაწერის უფლება:

```bash
chown -R www-data:www-data /var/www/anonchat
chmod -R 755 /var/www/anonchat
```

თუ Apache მუშაობს სხვა მომხმარებლით, შეცვალეთ `www-data` შესაბამისად.

### 3. Apache ვირტუალური ჰოსტი

შექმენით ფაილი `/etc/apache2/sites-available/anonchat.conf`:

```apache
<VirtualHost *:80>
    ServerName anonchat.local
    DocumentRoot /var/www/anonchat

    <Directory /var/www/anonchat>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/anonchat_error.log
    CustomLog ${APACHE_LOG_DIR}/anonchat_access.log combined
</VirtualHost>
```

### 4. ჩართეთ საიტი

```bash
a2ensite anonchat.conf
a2enmod rewrite
systemctl reload apache2
```

### 5. PHP გაფართოებები

დარწმუნდით, რომ `pdo_sqlite` ჩართულია:

```bash
php -m | grep pdo_sqlite
```

თუ არ არის ნაჩვენები:

```bash
apt install php-sqlite3
systemctl restart apache2
```

### 6. SELinux/AppArmor (თუ ჩართულია)

SELinux-ზე:

```bash
semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/anonchat(/.*)?"
restorecon -Rv /var/www/anonchat
```

AppArmor-ზე:
```bash
aa-complain /usr/sbin/apache2
```

## ალტერნატივა: ჩაშენებული PHP სერვერი

ინსტალაცია არ არის საჭირო, თუ გსურთ სწრაფი ტესტირება:

```bash
cd GGanon
php -S 0.0.0.0:8080 -t chat2
```

გახსენით ბრაუზერში: `http://localhost:8080`

## მუშაობის პრინციპი

- ყველა მონაცემი ინახება `chat2/chat.db` ფაილში (SQLite)
- ბაზა და ცხრილები იქმნება ავტომატურად პირველივე მოთხოვნაზე
- არ არის საჭირო `npm`, `composer` ან სხვა პაკეტების მენეჯერი
- მაქსიმუმ 2 მონაწილე ოთახში (1v1)
- ყველაფერი მუშაობს ერთ `index.php` ფაილზე
