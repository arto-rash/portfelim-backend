#!/usr/bin/env bash
# First-boot hardening + Docker install for the Portfelim backend droplet.
# Idempotent: safe to re-run. Run as root:  ssh portfelim 'bash -s' < deploy/bootstrap.sh
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
export NEEDRESTART_MODE=a
export NEEDRESTART_SUSPEND=1

echo "### 1/8 base packages"
apt-get update -y
apt-get install -y ca-certificates curl gnupg ufw fail2ban unattended-upgrades rclone git

echo "### 2/8 automatic security updates"
cat >/etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF

echo "### 3/8 swap (2G)"
if ! swapon --show | grep -q /swapfile; then
  fallocate -l 2G /swapfile || dd if=/dev/zero of=/swapfile bs=1M count=2048
  chmod 600 /swapfile; mkswap /swapfile; swapon /swapfile
  grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
  sysctl -w vm.swappiness=10 >/dev/null
  grep -q swappiness /etc/sysctl.conf || echo 'vm.swappiness=10' >> /etc/sysctl.conf
  echo "swap created"
else echo "swap already present"; fi

echo "### 4/8 docker"
if ! command -v docker >/dev/null; then
  curl -fsSL https://get.docker.com | sh
else echo "docker present: $(docker --version)"; fi
systemctl enable --now docker

echo "### 5/8 deploy user"
if ! id deploy >/dev/null 2>&1; then
  adduser --disabled-password --gecos "" deploy
fi
usermod -aG docker deploy
install -d -m700 -o deploy -g deploy /home/deploy/.ssh
cp /root/.ssh/authorized_keys /home/deploy/.ssh/authorized_keys
chown deploy:deploy /home/deploy/.ssh/authorized_keys
chmod 600 /home/deploy/.ssh/authorized_keys
install -d -o deploy -g deploy /opt/portfelim

echo "### 6/8 firewall"
ufw allow OpenSSH >/dev/null 2>&1 || ufw allow 22/tcp
ufw allow 80/tcp; ufw allow 443/tcp
ufw --force enable
ufw status verbose | head -12

echo "### 7/8 fail2ban"
cat >/etc/fail2ban/jail.local <<'EOF'
[sshd]
enabled = true
bantime = 1h
maxretry = 5
EOF
systemctl enable --now fail2ban
systemctl restart fail2ban

echo "### 8/8 github deploy key (read-only, for git pull)"
sudo -u deploy bash -c '
  set -e
  mkdir -p ~/.ssh; chmod 700 ~/.ssh
  [ -f ~/.ssh/github_deploy ] || ssh-keygen -t ed25519 -N "" -C "portfelim-droplet" -f ~/.ssh/github_deploy
  if ! grep -q "Host github.com" ~/.ssh/config 2>/dev/null; then
    cat >> ~/.ssh/config <<EOF
Host github.com
    HostName github.com
    User git
    IdentityFile ~/.ssh/github_deploy
    IdentitiesOnly yes
    StrictHostKeyChecking accept-new
EOF
  fi
  chmod 600 ~/.ssh/config
'
echo
echo "======================= GITHUB DEPLOY KEY (add as read-only) ======================="
cat /home/deploy/.ssh/github_deploy.pub
echo "===================================================================================="
echo
echo "### BOOTSTRAP DONE"
