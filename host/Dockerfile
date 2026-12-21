# The standalone host as an image (SPEC.md section 9.1), built from a Mapin checkout:
#
#   docker build -f host/Dockerfile -t mapin-host .
#
# Mount the project read-only at /project and give the graph its own writable folder:
#
#   docker run --rm --network none --user "$(id -u):$(id -g)" \
#     -v "$PWD":/project:ro -v "$PWD/.mapin":/graph \
#     mapin-host --graph=/graph/graph.sqlite build
#
# The image reads nothing from the network and needs none: --network none is the intended way
# to run it.

FROM php:8.4-cli-alpine AS base
# git: Mapin compares the graph against the project's HEAD (mapin:doctor, the graph block of
# every answer). libstdc++ and libgcc: what the Node binary below links against.
RUN apk add --no-cache git libstdc++ libgcc
# Node, only to remove TypeScript types before Mapin parses a .ts file (module.stripTypeScriptTypes,
# SPEC.md section 4.9). Pinned, because what strip mode accepts is Node's, not Mapin's. Just the
# binary: no npm, nothing installed with it.
COPY --from=node:22.24.0-alpine /usr/local/bin/node /usr/local/bin/node

FROM base AS deps
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /opt/mapin
COPY composer.json LICENSE ./
COPY config ./config
COPY src ./src
COPY host/composer.json ./host/
COPY host/bin ./host/bin
RUN cd host \
    && composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader \
    && rm -rf /root/.composer /tmp/*

FROM base
COPY --from=deps /opt/mapin /opt/mapin
# The project is mounted from the host machine and is usually owned by someone other than the
# user the container runs as; git refuses such a folder unless it is listed here. Only the mount
# point is trusted, and Mapin only reads it.
RUN git config --system --add safe.directory /project
ENV HOME=/tmp
WORKDIR /project
ENTRYPOINT ["php", "/opt/mapin/host/bin/mapin"]
