# A host that only offers php-cgi: no CLI binary of PHP can be found
FROM debian:trixie-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates lighttpd unzip \
        php-cgi php-curl php-gd php-intl php-mbstring php-sqlite3 php-xml php-zip \
    && rm -rf /var/lib/apt/lists/* \
    && rm -f /etc/alternatives/php /usr/bin/php /usr/bin/php8* /usr/bin/phpdbg* \
    && ln -s php-cgi /usr/bin/php \
    && printf 'memory_limit = 512M\nmax_execution_time = 240\n' > "$(ls -d /etc/php/*/cgi/conf.d)/99-installer.ini" \
    && install -d -o www-data -g www-data /site /site/public \
    # Fails if there is still a binary with another SAPI
    && for binary in /usr/bin/php*; do "$binary" -v | grep -q '(cgi-fcgi)' || { echo "$binary is not php-cgi"; exit 1; }; done

COPY lighttpd.conf /etc/lighttpd/lighttpd.conf

EXPOSE 80
CMD ["lighttpd", "-D", "-f", "/etc/lighttpd/lighttpd.conf"]
