terraform {
  required_version = ">= 1.5"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = ">= 5.40"
    }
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

# The default VPC and its subnets — assumed present (preflight in deploy-scanner.sh
# fails fast if absent rather than creating one, keeping teardown residue-free).
data "aws_vpc" "default" {
  default = true
}

data "aws_subnets" "default" {
  filter {
    name   = "vpc-id"
    values = [data.aws_vpc.default.id]
  }
}

# Latest Ubuntu 24.04 LTS AMI for the region, resolved from Canonical's public
# SSM parameter so no AMI id is hardcoded.
data "aws_ssm_parameter" "ubuntu" {
  name = "/aws/service/canonical/ubuntu/server/24.04/stable/current/amd64/hvm/ebs-gp3/ami-id"
}

resource "aws_key_pair" "scanner" {
  key_name   = "${var.project_tag}-key"
  public_key = file(pathexpand(var.ssh_public_key_path))
}

resource "aws_security_group" "scanner" {
  name_prefix = "${var.project_tag}-"
  description = "Scanner instance: SSH from operator only, all egress."
  vpc_id      = data.aws_vpc.default.id

  ingress {
    description = "SSH from operator"
    from_port   = 22
    to_port     = 22
    protocol    = "tcp"
    cidr_blocks = [var.operator_cidr]
  }

  ingress {
    description = "HTTPS (Caddy edge) from operator only"
    from_port   = 443
    to_port     = 443
    protocol    = "tcp"
    cidr_blocks = [var.operator_cidr]
  }

  egress {
    description = "All outbound (scan targets + OSV advisory sync)"
    from_port   = 0
    to_port     = 0
    protocol    = "-1"
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = {
    Name = "${var.project_tag}-sg"
  }
}

resource "aws_instance" "scanner" {
  ami                         = nonsensitive(data.aws_ssm_parameter.ubuntu.value)
  instance_type               = var.instance_type
  subnet_id                   = element(tolist(data.aws_subnets.default.ids), 0)
  vpc_security_group_ids      = [aws_security_group.scanner.id]
  key_name                    = aws_key_pair.scanner.key_name
  associate_public_ip_address = true
  user_data                   = templatefile("${path.module}/cloud-init.yaml.tftpl", {})

  root_block_device {
    volume_size           = 10
    volume_type           = "gp3"
    delete_on_termination = true
  }

  tags = {
    Name = "${var.project_tag}"
  }
}
