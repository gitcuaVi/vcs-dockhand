# =========================
# Stage 1: Builder
# =========================
FROM node:10-alpine AS builder
WORKDIR /usr/src/app
COPY src/ ./
RUN rm -rf node_modules
RUN npm install --only=production
# =========================
# Stage 2: Runtime
# =========================
FROM node:10-alpine
RUN apk add --no-cache tzdata \
    && npm install -g pm2@4.5.6
WORKDIR /usr/src/app
ENV TZ=Asia/Ho_Chi_Minh
ENV PORT=3000
COPY --from=builder /usr/src/app ./
EXPOSE 3000 3002 3001
# CMD ["pm2-runtime", "freshdesk_connector.js", "ami_for_connector_sv77.js"]
CMD ["pm2-runtime", "ecosystem.config.js"]
