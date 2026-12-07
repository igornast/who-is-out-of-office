FROM php:8.5-fpm AS app

RUN apt-get clean && apt-get update && apt-get install -y --fix-missing --no-install-recommends \
    zlib1g-dev \
    libmemcached-dev \
    libicu-dev \
    libssl-dev \
    librabbitmq-dev \
    libzip-dev \
    libonig-dev \
    zip \
    unzip \
    make \
    curl \
    git \
    bash \
    apt-file \
    libxml2-dev \
    libpq-dev \
    libpng-dev \
    libjpeg-dev \
    libwebp-dev \
    libfreetype6-dev

RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp

RUN docker-php-ext-install \
    zip \
    mysqli \
    pdo_mysql \
    soap \
    gettext \
    bcmath \
    intl \
    exif \
    gd

RUN rm -rf /var/cache/apk/* && rm -rf /tmp/* && rm -rf /var/lib/apt/lists/*
RUN curl --insecure https://getcomposer.org/composer.phar -o /usr/bin/composer && chmod +x /usr/bin/composer

RUN curl -fsSL https://github.com/php/pie/releases/latest/download/pie.phar -o /usr/local/bin/pie && chmod +x /usr/local/bin/pie
RUN pie install xdebug/xdebug:^3.5.1
RUN composer self-update

RUN curl --proto '=https' --tlsv1.2 -sSf https://just.systems/install.sh | bash -s -- --to /usr/local/bin

COPY docker/php/bin /usr/local/bin/
RUN chmod -R +x /usr/local/bin/

FROM app AS prod

ENV APP_ENV=prod

WORKDIR /var/www

COPY app/composer.json app/composer.lock app/symfony.lock app/.env app/importmap.php ./
COPY app/assets assets/
COPY app/bin bin/
COPY app/config config/
COPY app/migrations migrations/
COPY app/public public/
COPY app/src src/
COPY app/templates templates/
COPY app/translations translations/

RUN composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --no-interaction && \
    /var/www/bin/console cache:warmup

RUN chmod -R a+rX /var/www

COPY docker/php/conf/php.prod.ini /usr/local/etc/php/conf.d/zz-app.ini

CMD ["start-fpm"]

FROM app AS local
RUN docker-php-ext-enable xdebug

RUN apt-get clean && apt-get update && apt-get install -y --fix-missing --no-install-recommends \
    default-mysql-client-core \
    chromium \
    chromium-driver

ENV PANTHER_NO_SANDBOX=1
ENV PANTHER_CHROME_ARGUMENTS='--disable-dev-shm-usage --no-sandbox'

WORKDIR /var/www

CMD ["dev-start-fpm"]
