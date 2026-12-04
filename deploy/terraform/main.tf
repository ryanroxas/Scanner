terraform {
  required_version = ">= 1.5"

  required_providers {
    aws    = { source = "hashicorp/aws", version = ">= 5.40" }
    tls    = { source = "hashicorp/tls", version = ">= 4.0" }
    random = { source = "hashicorp/random", version = ">= 3.5" }
    http   = { source = "hashicorp/http", version = ">= 3.4" }
    null   = { source = "hashicorp/null", version = ">= 3.2" }
  }
}

provider "aws" {
  region = var.region

  default_tags {
    tags = {
      Project = var.project_tag
    }
  }
}

# --- Operator source IP (for the security group), unless one is supplied --------
data "http" "my_ip" {
  count = var.operator_cidr == "" ? 1 : 0
  url   = "https://checkip.amazonaws.com"
}

locals {
  operator_cidr = var.operator_cidr != "" ? var.operator_cidr : "${trimspace(data.http.my_ip[0].response_body)}/32"
}

# --- Network + image -----------------------------------------------------------
data "aws_vpc" "default" {
  default = true
}

data "aws_subnets" "default" {
  filter {
    name   = "vpc-id"
    values = [data.aws_vpc.default.id]
  }
}

data "aws_ssm_parameter" "ubuntu" {
  name = "/aws/service/canonical/ubuntu/server/24.04/stable/current/amd64/hvm/ebs-gp3/ami-id"
}

# --- Generated secrets (keeps `terraform apply` fully self-contained) -----------
resource "random_password" "admin" {
  count   = var.admin_password == "" ? 1 : 0
  length  = 20
  special = false
}

resource "random_id" "app_key" {
  byte_length = 32
}

locals {
  admin_password = var.admin_password != "" ? var.admin_password : random_password.admin[0].result
  app_key        = "base64:${random_id.app_key.b64_std}"
}

resource "tls_private_key" "edge" {
  algorithm = "RSA"
  rsa_bits  = 2048
}

resource "tls_self_signed_cert" "edge" {
  private_key_pem = tls_private_key.edge.private_key_pem

  subject {
    common_name = "scanner.local"
  }

  dns_names             = ["scanner.local", aws_instance.scanner.public_dns]
  ip_addresses          = [aws_instance.scanner.public_ip]
  validity_period_hours = 87600 # 10 years
  allowed_uses          = ["key_encipherment", "digital_signature", "server_auth"]
}

# --- Rendered stack config -----------------------------------------------------
locals {
  scanner_env = <<-EOT
    APP_ENV=production
    APP_DEBUG=false
    APP_KEY=${local.app_key}
    APP_URL=https://${aws_instance.scanner.public_dns}

    DB_CONNECTION=sqlite
    DB_DATABASE=/data/database.sqlite

    QUEUE_CONNECTION=database
    CACHE_STORE=database
    SESSION_DRIVER=database

    MAIL_MAILER=log

    SCANNER_ADMIN_EMAIL=${var.admin_email}
    SCANNER_ADMIN_PASSWORD=${local.admin_password}
  EOT

  # Edge TLS on :443 for any Host (direct IP or scanner.local), reverse-proxied
  # to the FrankenPHP app. Only 443 is open (security group), so no :80 redirect.
  caddyfile = <<-EOT
    {
    	auto_https disable_redirects
    }

    :443 {
    	tls /certs/scanner.crt /certs/scanner.key

    	reverse_proxy app:8000 {
    		header_up X-Forwarded-Proto https
    		header_up X-Forwarded-Host {host}
    	}
    }
  EOT
}

# --- SSH key + security group --------------------------------------------------
resource "aws_key_pair" "scanner" {
  key_name   = "${var.project_tag}-key"
  public_key = file(pathexpand(var.ssh_public_key_path))
}

resource "aws_security_group" "scanner" {
  name_prefix = "${var.project_tag}-"
  description = "Scanner instance: SSH + HTTPS from operator only, all egress."
  vpc_id      = data.aws_vpc.default.id

  ingress {
    description = "SSH from operator"
    from_port   = 22
    to_port     = 22
    protocol    = "tcp"
    cidr_blocks = [local.operator_cidr]
  }

  ingress {
    description = "HTTPS (Caddy edge) from operator only"
    from_port   = 443
    to_port     = 443
    protocol    = "tcp"
    cidr_blocks = [local.operator_cidr]
  }

  egress {
    description = "All outbound (scan targets + OSV advisory sync)"
    from_port   = 0
    to_port     = 0
    protocol    = "-1"
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = { Name = "${var.project_tag}-sg" }
}

# --- Instance ------------------------------------------------------------------
resource "aws_instance" "scanner" {
  ami                         = nonsensitive(data.aws_ssm_parameter.ubuntu.value)
  instance_type               = var.instance_type
  subnet_id                   = element(tolist(data.aws_subnets.default.ids), 0)
  vpc_security_group_ids      = [aws_security_group.scanner.id]
  key_name                    = aws_key_pair.scanner.key_name
  associate_public_ip_address = true
  user_data                   = templatefile("${path.module}/cloud-init.yaml.tftpl", {})

  root_block_device {
    volume_size           = 12
    volume_type           = "gp3"
    delete_on_termination = true
  }

  tags = { Name = var.project_tag }
}

# --- Bundle the app source (no vendor/node_modules — built inside the image) ----
resource "null_resource" "bundle" {
  triggers = {
    always = timestamp()
  }

  provisioner "local-exec" {
    command = <<-EOT
      mkdir -p '${path.module}/.build'
      tar czf '${path.module}/.build/app.tgz' -C '${path.module}/../..' \
        --exclude=./vendor \
        --exclude=./node_modules \
        --exclude=./.git \
        --exclude=./deploy/secrets \
        --exclude='./deploy/terraform/.terraform' \
        --exclude='./deploy/terraform/.build' \
        --exclude='./deploy/terraform-proxmox/.terraform' \
        --exclude='./deploy/terraform*/*.tfstate*' \
        --exclude=./public/build \
        .
    EOT
  }
}

# --- One-shot deploy over SSH (runs during `terraform apply`) -------------------
resource "null_resource" "deploy" {
  depends_on = [null_resource.bundle, tls_self_signed_cert.edge]

  triggers = {
    instance = aws_instance.scanner.id
    bundle   = timestamp()
  }

  connection {
    type        = "ssh"
    host        = aws_instance.scanner.public_ip
    user        = "ubuntu"
    private_key = file(pathexpand(var.ssh_private_key_path))
    timeout     = "5m"
  }

  # Deliver the app bundle and the generated secrets.
  provisioner "file" {
    source      = "${path.module}/.build/app.tgz"
    destination = "/tmp/app.tgz"
  }
  provisioner "file" {
    content     = local.scanner_env
    destination = "/tmp/scanner.env"
  }
  provisioner "file" {
    content     = local.caddyfile
    destination = "/tmp/Caddyfile"
  }
  provisioner "file" {
    content     = tls_self_signed_cert.edge.cert_pem
    destination = "/tmp/scanner.crt"
  }
  provisioner "file" {
    content     = tls_private_key.edge.private_key_pem
    destination = "/tmp/scanner.key"
  }

  # Extract, place secrets, and run the existing idempotent provisioner.
  provisioner "remote-exec" {
    inline = [
      "cloud-init status --wait || true",
      "sudo mkdir -p /opt/scanner",
      "sudo tar xzf /tmp/app.tgz -C /opt/scanner",
      "sudo mkdir -p /opt/scanner/deploy/secrets",
      "sudo mv /tmp/scanner.env /opt/scanner/deploy/secrets/scanner.env",
      "sudo mv /tmp/Caddyfile   /opt/scanner/deploy/secrets/Caddyfile",
      "sudo mv /tmp/scanner.crt /opt/scanner/deploy/secrets/scanner.crt",
      "sudo mv /tmp/scanner.key /opt/scanner/deploy/secrets/scanner.key",
      "sudo chmod 600 /opt/scanner/deploy/secrets/scanner.key /opt/scanner/deploy/secrets/scanner.env",
      "sudo SCANNER_SETUP_UFW=0 bash /opt/scanner/deploy/provision.sh",
    ]
  }
}
