FROM mcs-phase3-frontend:synthetic

COPY nginx.conf /etc/nginx/conf.d/default.conf
HEALTHCHECK --interval=10s --timeout=5s --retries=5 CMD wget -q --spider http://10.77.29.14/health || exit 1
