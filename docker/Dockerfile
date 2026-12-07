# 阶段1-地基版：PHP 8.3-FPM + 常用扩展
# 阶段4 将在此基础切换 Octane + FrankenPHP（多阶段构建）
FROM php:8.4-fpm-alpine

# 直接用镜像内置的 $PHPIZE_DEPS（Alpine 版不含 dpkg-dev）。
# 切勿手动 ARG 覆盖并塞入 dpkg-dev：Alpine 的 dpkg-architecture 会调用
# dpkg --print-architecture，而 Alpine 无真正 dpkg 二进制 -> pecl install 失败。
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers \
    && apk add --no-cache libzip-dev libpng-dev jpeg-dev freetype-dev supervisor \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) pdo_mysql zip gd bcmath opcache pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# 种子数据 7.3 万行批量插入需要更大内存
RUN echo 'memory_limit=512M' > /usr/local/etc/php/conf.d/20-memory.ini

# OPcache 必开：阶段1 就能拿到的零成本收益
RUN { \
      echo 'opcache.enable=1'; \
      echo 'opcache.memory_consumption=128'; \
      echo 'opcache.interned_strings_buffer=8'; \
      echo 'opcache.max_accelerated_files=10000'; \
      echo 'opcache.validate_timestamps=1'; \
      echo 'opcache.revalidate_freq=2'; \
    } > /usr/local/etc/php/conf.d/10-opcache.ini

WORKDIR /var/www/html

EXPOSE 9000
CMD ["php-fpm"]
