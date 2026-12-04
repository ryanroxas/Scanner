terraform {
  required_version = ">= 1.5"

  required_providers {
    proxmox = {
      source  = "bpg/proxmox"
      version = "~> 0.123"
    }
  }
}

# API-only: endpoint + token, no `ssh` block. The image download and the disk
# import both run server-side over the Proxmox API (PVE >= 8.2), so no SSH access
# to the node is needed.
provider "proxmox" {
  endpoint  = var.proxmox_endpoint
  api_token = var.proxmox_api_token
  insecure  = var.proxmox_insecure
}

# Pull the UNCOMPRESSED Ubuntu cloud image into the image datastore as an
# importable disk image (API fetch; the node downloads the URL).
resource "proxmox_virtual_environment_download_file" "ubuntu" {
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

  # Disk imported server-side from the downloaded image (API, no SSH).
  disk {
    datastore_id = var.vm_datastore
    import_from  = proxmox_virtual_environment_download_file.ubuntu.id
    interface    = "scsi0"
    size         = var.disk_gb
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
}
