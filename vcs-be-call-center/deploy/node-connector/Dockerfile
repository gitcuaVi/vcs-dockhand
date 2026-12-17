# =========================
# Stage 1: Builder
# =========================
FROM node:24-alpine AS builder
WORKDIR /usr/src/app
# Install from the committed lockfile only (the one scanned by SCA)
COPY src/package.json src/package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund
COPY src/ ./
RUN rm -rf tests
# =========================
# Stage 2: Runtime
# =========================
FROM node:24-alpine
RUN apk add --no-cache tzdata \
    && npm install -g pm2@7.1.4 --no-audit --no-fund
WORKDIR /usr/src/app
ENV TZ=Asia/Ho_Chi_Minh
ENV PORT=3000
COPY --from=builder /usr/src/app ./
EXPOSE 3000 3002 3001
CMD ["pm2-runtime", "ecosystem.config.js"]
