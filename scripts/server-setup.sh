#!/bin/bash
set -e

echo "=== Installing Docker ==="
curl -fsSL https://get.docker.com | sh
systemctl enable --now docker

echo "=== Creating deploy user ==="
useradd -m -s /bin/bash -G docker deploy
mkdir -p /home/deploy/.ssh
cp /root/.ssh/authorized_keys /home/deploy/.ssh/
chown -R deploy:deploy /home/deploy/.ssh
chmod 700 /home/deploy/.ssh
chmod 600 /home/deploy/.ssh/authorized_keys

echo "=== Creating application directory ==="
mkdir -p /srv/crockenhill
chown deploy:deploy /srv/crockenhill

echo "=== Configuring firewall ==="
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable

echo "=== Setup complete ==="
echo ""
echo "Next steps:"
echo "1. Add the deploy user's SSH private key to GitHub Actions secrets as PROD_SSH_KEY (the public key stays on the server in authorized_keys)"
echo "2. Copy docker-compose.prod.yml and Caddyfile to /srv/crockenhill/ and check the file's sha256 against docker/production/compose.sha256"
echo "3. Create /srv/crockenhill/.env.production with your credentials"
echo "4. Start the dependencies (the app image is chosen by each release):"
echo "   APP_IMAGE_DIGEST=sha256:$(printf '0%.0s' {1..64}) RELEASE_SHA=unset docker compose -f docker-compose.prod.yml --env-file .env.production up -d mysql redis"
echo "5. Run the Deploy workflow, then: docker compose -f docker-compose.prod.yml --env-file .env.production --env-file releases/running.env up -d --no-deps caddy"
