# syntax=docker/dockerfile:1
FROM node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb AS build
WORKDIR /showcase
ARG SHOWCASE_SDK_VERSION
COPY .artifacts/execkernel-sdk-${SHOWCASE_SDK_VERSION}.tgz /showcase/.artifacts/
ARG SHOWCASE_SDK_SHA256
RUN test "${#SHOWCASE_SDK_SHA256}" -eq 64 && echo "${SHOWCASE_SDK_SHA256}  /showcase/.artifacts/execkernel-sdk-${SHOWCASE_SDK_VERSION}.tgz" | sha256sum -c -
COPY shared/server/ts/ /shared/
WORKDIR /showcase/technical-support/backend
COPY technical-support/backend/package.json technical-support/backend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY technical-support/backend/ ./
RUN cp -a /shared ./src/shared && npm test && npm run typecheck && npm run build && npm prune --omit=dev --ignore-scripts --no-audit --no-fund
WORKDIR /showcase/booking-assistant/backend
COPY booking-assistant/backend/package.json booking-assistant/backend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY booking-assistant/backend/ ./
RUN cp -a /shared ./src/shared && npm test && npm run typecheck && npm run build && npm prune --omit=dev --ignore-scripts --no-audit --no-fund
FROM node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb
WORKDIR /app
RUN mkdir -p /var/lib/showcase/technical-support /var/lib/showcase/booking-assistant && chown -R node:node /var/lib/showcase && chmod 0700 /var/lib/showcase /var/lib/showcase/*
COPY --from=build /showcase/technical-support/backend/node_modules /app/technical-support/node_modules
COPY --from=build /showcase/technical-support/backend/build /app/technical-support/build
COPY technical-support/fixtures/ /app/technical-support/fixtures/
COPY --from=build /showcase/booking-assistant/backend/node_modules /app/booking-assistant/node_modules
COPY --from=build /showcase/booking-assistant/backend/build /app/booking-assistant/build
COPY booking-assistant/fixtures/ /app/booking-assistant/fixtures/
COPY webhook-lab/receiver/receive.cjs /app/webhook-lab/receive.cjs
COPY infrastructure/docker/node-runtime.cjs /app/runtime.cjs
ENV NODE_ENV=production
USER node
EXPOSE 8080
CMD ["node","/app/runtime.cjs"]
