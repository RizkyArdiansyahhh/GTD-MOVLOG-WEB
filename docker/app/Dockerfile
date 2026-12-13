FROM php:8.4-fpm

# Install system dependencies
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libpq-dev \
    libzip-dev \
    libicu-dev \
    libfreetype6-dev \
    libjpeg62-turbo-dev \
    zip \
    unzip \
    supervisor \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
        pdo \
        pdo_pgsql \
        pgsql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        intl \
        zip \
        opcache \
        sockets

# Install Redis extension
RUN pecl channel-update pecl.php.net \
    && pecl install redis \
    && docker-php-ext-enable redis

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Install Node.js 22 LTS
RUN curl -fsSL https://deb.nodesource.com/setup_22.x | bash - \
    && apt-get install -y nodejs \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Set working directory
WORKDIR /var/www/html

# Copy PHP configuration
COPY docker/app/php.ini /usr/local/etc/php/conf.d/custom.ini
COPY docker/app/opcache.ini /usr/local/etc/php/conf.d/opcache.ini

# Prefer IPv4 over IPv6 for outbound connections (e.g. Gmail SMTP in Docker bridge networks)
RUN echo "precedence ::ffff:0:0/96  100" >> /etc/gai.conf

# Create system user to run Composer and Artisan
RUN groupadd --gid 1000 www && \
    useradd --uid 1000 --gid www --shell /bin/bash --create-home www

# Copy existing application directory permissions
COPY --chown=www:www . .

# Change current user to www
USER www

EXPOSE 9000

CMD ["php-fpm"]
