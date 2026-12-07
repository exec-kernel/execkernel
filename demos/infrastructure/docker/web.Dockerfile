# syntax=docker/dockerfile:1
FROM node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb AS build
WORKDIR /build
COPY shared/ui/ /shared/ui/
COPY shared/contracts/ /shared/contracts/
COPY shared/inspector/ /shared/inspector/
COPY shared/testing/ /shared/testing/
WORKDIR /build/showcase
COPY showcase/frontend/package.json showcase/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY showcase/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/returns-center
COPY returns-center/frontend/package.json returns-center/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY returns-center/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/product-configurator
COPY product-configurator/frontend/package.json product-configurator/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY product-configurator/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/technical-support
COPY technical-support/frontend/package.json technical-support/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY technical-support/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/booking-assistant
COPY booking-assistant/frontend/package.json booking-assistant/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY booking-assistant/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/graph-basics
COPY graph-basics/frontend/package.json graph-basics/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY graph-basics/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/labels-metadata
COPY labels-metadata/frontend/package.json labels-metadata/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY labels-metadata/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/terminal-outputs
COPY terminal-outputs/frontend/package.json terminal-outputs/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY terminal-outputs/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/context-conditions
COPY context-conditions/frontend/package.json context-conditions/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY context-conditions/frontend/ ./
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/custom-rules
COPY custom-rules/frontend/package.json custom-rules/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY custom-rules/frontend/ ./
COPY custom-rules/backend/src/full_boxes.rule custom-rules/backend/src/RuleRegistration.php ./extension-source/
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/chart-lab
COPY chart-lab/frontend/package.json chart-lab/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY chart-lab/frontend/ ./
COPY chart-lab/backend/src/chart-plugin.json chart-lab/backend/src/ChartPlugin.php chart-lab/backend/src/ChartPayloadHook.php chart-lab/backend/src/PluginRegistration.php chart-lab/graphs/chart-lab.v1.json ./extension-source/
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/webhook-lab
COPY webhook-lab/frontend/package.json webhook-lab/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY webhook-lab/frontend/ ./
COPY webhook-lab/backend/src/Delivery.php webhook-lab/backend/src/WebhookLabService.php webhook-lab/receiver/receive.cjs webhook-lab/graphs/webhook-lab.v1.json ./extension-source/
RUN cp -a /shared ./shared && npm test && npm run build
WORKDIR /build/qr-pass
COPY qr-pass/frontend/package.json qr-pass/frontend/package-lock.json ./
RUN --mount=type=cache,target=/root/.npm,sharing=locked npm ci --ignore-scripts --no-audit --no-fund
COPY qr-pass/frontend/ ./
COPY qr-pass/graphs/qr-pass.v1.json qr-pass/backend/src/qr-pass-plugin.json qr-pass/backend/src/QrPassType.php qr-pass/backend/src/QrPassPayloadHook.php qr-pass/backend/src/QrPassPlugin.php qr-pass/backend/src/PluginRegistration.php ./extension-source/
RUN cp -a /shared ./shared && npm test && npm run build
FROM nginx:1.29-alpine@sha256:5616878291a2eed594aee8db4dade5878cf7edcb475e59193904b198d9b830de
RUN mkdir -p /run/showcase && chown nginx:nginx /run/showcase && chmod 0755 /run/showcase
RUN rm -rf /usr/share/nginx/html/*
COPY --from=build /build/showcase/dist/ /usr/share/nginx/html/
COPY --from=build /build/returns-center/dist/ /usr/share/nginx/html/returns/
COPY --from=build /build/product-configurator/dist/ /usr/share/nginx/html/configurator/
COPY --from=build /build/technical-support/dist/ /usr/share/nginx/html/support/
COPY --from=build /build/booking-assistant/dist/ /usr/share/nginx/html/booking/
COPY --from=build /build/graph-basics/dist/ /usr/share/nginx/html/graph-basics/
COPY --from=build /build/labels-metadata/dist/ /usr/share/nginx/html/labels-metadata/
COPY --from=build /build/terminal-outputs/dist/ /usr/share/nginx/html/terminal-outputs/
COPY --from=build /build/context-conditions/dist/ /usr/share/nginx/html/context-conditions/
COPY --from=build /build/custom-rules/dist/ /usr/share/nginx/html/custom-rules/
COPY --from=build /build/chart-lab/dist/ /usr/share/nginx/html/chart-lab/
COPY --from=build /build/webhook-lab/dist/ /usr/share/nginx/html/webhook-lab/
COPY --from=build /build/qr-pass/dist/ /usr/share/nginx/html/qr-pass/
COPY infrastructure/licenses/ /usr/share/nginx/html/licenses/
COPY infrastructure/nginx/gateway.conf /etc/nginx/showcase.conf.template
COPY infrastructure/nginx/robots-private.txt /etc/nginx/robots-private.txt
COPY infrastructure/docker/web-start.sh /usr/local/bin/showcase-web-start
USER nginx
EXPOSE 8080 8081
ENTRYPOINT ["/bin/sh","/usr/local/bin/showcase-web-start"]
