FROM php:8.2-apache

# Install PHP extensions and Composer
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd mysqli pdo pdo_mysql \
    && curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer \
    && rm -rf /var/lib/apt/lists/*

# Enable Apache mod_rewrite (if you use .htaccess or clean URLs)
RUN a2enmod rewrite

# Install dependencies before copying application source for better build caching.
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Copy only application files; secrets, exports, uploads, and repository history stay out.
COPY .htaccess index.php ./
COPY admin/ ./admin/
COPY api/ ./api/
COPY assets/ ./assets/
COPY auth/ ./auth/
COPY config/ ./config/
COPY database/*.php ./database/
COPY includes/ ./includes/
COPY student/ ./student/
COPY vendor/.htaccess ./vendor/.htaccess
COPY uploads/.htaccess ./uploads/.htaccess
COPY uploads/payment-proofs/.htaccess ./uploads/payment-proofs/.htaccess
COPY uploads/products/.htaccess ./uploads/products/.htaccess
COPY uploads/profile-photos/.htaccess ./uploads/profile-photos/.htaccess

# Set proper permissions
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80