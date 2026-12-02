FROM node:20-bookworm@sha256:8f693eaa7e0a8e71560c9a82b55fd54c2ae920a2ba5d2cde28bac7d1c01c9ba5

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
ENV PLAYWRIGHT_BROWSERS_PATH=/ms-playwright
RUN npx playwright install --with-deps chromium
COPY playwright.config.js preflight.js fixtures.js operator-fixtures.js reporter.js reception.spec.js doctor-authorization.spec.js ./
RUN chown -R node:node /app
USER node
CMD ["npm", "test"]
