#!/bin/sh
# Entry point of the production app container.
#
# Before PHP-FPM starts, it builds Laravel's caches (configuration, routes,
# events, views) from this container's environment, so they always match the
# deployed code and docker-aws/app.env.
#
# It never runs migrations, seeders or anything else that touches the
# database: those are deliberate, manual steps (see docker-aws/README.md).
# Any other command, such as `php artisan ...`, is run as given.
set -eu

if [ "${1:-}" = "php-fpm" ]; then
    if [ -z "${APP_KEY:-}" ]; then
        echo "rasahub: APP_KEY is not set. Set it in docker-aws/app.env (see docker-aws/README.md)." >&2
        exit 1
    fi

    if [ "${APP_DEBUG:-false}" = "true" ]; then
        echo "rasahub: warning: APP_DEBUG is true. Never leave debug mode on in production." >&2
    fi

    php artisan optimize
fi

exec "$@"
