terraform {
  required_version = ">= 1.5"

  required_providers {
    proxmox = {
      source  = "bpg/proxmox"
      version = "~> 0.123"
    }
  }
}

# The bpg provider performs disk-import (import_from) and snippet uploads over
# SSH to the node — the API cannot do them alone — so an `ssh` block is required.
# This machine's public key must be in root@<node>:~/.ssh/authorized_keys.
provider "proxmox" {
  endpoint  = var.proxmox_endpoint
  api_token = var.proxmox_api_token
  insecure  = var.proxmox_insecure

  ssh {
    agent       = false
    username    = "root"
    private_key = file(pathexpand(var.ssh_private_key_path))
  }
}

# Pull the UNCOMPRESSED Ubuntu cloud image into the image datastore as an
# importable disk image (API fetch; the node downloads the URL). Skipped when
# image_file_id is set (the operator pre-staged the image on the node).
resource "proxmox_virtual_environment_download_file" "ubuntu" {
  count        = var.image_file_id == "" ? 1 : 0
  content_type = "import"
  datastore_id = var.image_datastore
  node_name    = var.proxmox_node
  url          = var.ubuntu_image_url
  overwrite    = false
}

resource "proxmox_virtual_environment_vm" "scanner" {
  name      = var.project_tag
  node_name = var.proxmox_node
  tags      = [var.project_tag]

  # The Ubuntu cloud image ships without qemu-guest-agent; with the agent enabled
  # the provider would block waiting for it to report IPs. The IP is static and
  # known, so the agent is not needed.
  agent {
    enabled = false
  }

  cpu {
    cores = var.vcpus
    type  = "host"
  }

  memory {
    dedicated = var.memory_mb
  }

  scsi_hardware = "virtio-scsi-single"

  # Disk imported (over SSH) from either the pre-staged image (image_file_id) or
  # the API-downloaded one. import_from must point at an `import`-content volume
  # with a .qcow2/.raw extension.
  disk {
    datastore_id = var.vm_datastore
    import_from  = var.image_file_id != "" ? var.image_file_id : proxmox_virtual_environment_download_file.ubuntu[0].id
    interface    = "scsi0"
    size         = var.disk_gb
    discard      = "on"
    ssd          = true
  }

  network_device {
    bridge = var.network_bridge
  }

  operating_system {
    type = "l26"
  }

  # Native cloud-init (API-only, no snippet): static IP + SSH key for the default
  # `ubuntu` user, which inherits the image's NOPASSWD sudo.
  initialization {
    datastore_id = var.vm_datastore

    dns {
      servers = [var.dns]
    }

    ip_config {
      ipv4 {
        address = var.ip_cidr
        gateway = var.gateway
      }
    }

    user_account {
      username = "ubuntu"
      keys     = [trimspace(file(pathexpand(var.ssh_public_key_path)))]
    }
  }

  lifecycle {
    # The imported image id can churn; don't recreate the VM over it.
    ignore_changes = [disk[0].import_from]
  }
}
