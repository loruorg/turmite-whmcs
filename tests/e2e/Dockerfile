# PHP with the extensions and the ionCube loader that WHMCS needs. `shop.sh image` builds it.
FROM php:8.3-apache
RUN apt-get update -qq \
	&& apt-get install -y -qq --no-install-recommends curl libpng-dev libjpeg-dev libfreetype-dev libicu-dev libzip-dev libxml2-dev libgmp-dev unzip >/dev/null \
	&& docker-php-ext-configure gd --with-jpeg --with-freetype >/dev/null \
	&& docker-php-ext-install -j8 pdo_mysql mysqli gd intl zip soap bcmath gmp >/dev/null \
	&& curl -fsSL https://downloads.ioncube.com/loader_downloads/ioncube_loaders_lin_x86-64.tar.gz | tar -xzO ioncube/ioncube_loader_lin_8.3.so >/usr/local/lib/php/ioncube.so \
	&& echo 'zend_extension=/usr/local/lib/php/ioncube.so' >/usr/local/etc/php/conf.d/00-ioncube.ini \
	&& printf 'memory_limit=512M\nmax_execution_time=300\n' >/usr/local/etc/php/conf.d/shop.ini \
	&& a2enmod rewrite >/dev/null
