variable "proxmox_endpoint" {
  description = "Proxmox API URL, e.g. https://px.local:8006/ (from keys.txt via TF_VAR_proxmox_endpoint)."
  type        = string
}

variable "proxmox_api_token" {
  description = "Proxmox API token as USER@REALM!TOKENID=SECRET (from keys.txt via TF_VAR_proxmox_api_token)."
  type        = string
  sensitive   = true
}

variable "proxmox_insecure" {
  description = "Skip TLS verification of the Proxmox API (homelab self-signed cert)."
  type        = bool
  default     = true
}

variable "proxmox_node" {
  description = "Proxmox node to create the VM on."
  type        = string
  default     = "Px"
}

variable "vm_datastore" {
  description = "Datastore for the VM disk and cloud-init drive."
  type        = string
  default     = "lvm"
}

variable "image_datastore" {
  description = "Datastore that receives the downloaded cloud image (must accept the 'import' content type)."
  type        = string
  default     = "local"
}

variable "network_bridge" {
  description = "Bridge the VM NIC attaches to."
  type        = string
  default     = "vmbr0"
}

variable "ip_cidr" {
  description = "Static IPv4 address with prefix for the VM, e.g. 192.168.0.169/24."
  type        = string
  default     = "192.168.0.169/24"
}

variable "gateway" {
  description = "Default gateway for the VM."
  type        = string
  default     = "192.168.0.1"
}

variable "dns" {
  description = "DNS server for the VM."
  type        = string
  default     = "8.8.8.8"
}

variable "ssh_public_key_path" {
  description = "Path to the operator's SSH public key, injected via cloud-init."
  type        = string
  default     = "~/.ssh/id_ed25519.pub"
}

variable "project_tag" {
  description = "VM name and tag."
  type        = string
  default     = "jrox-scanner"
}

variable "vcpus" {
  description = "VM vCPU count."
  type        = number
  default     = 2
}

variable "memory_mb" {
  description = "VM RAM in MB."
  type        = number
  default     = 2048
}

variable "disk_gb" {
  description = "VM disk size in GB."
  type        = number
  default     = 20
}

variable "ubuntu_image_url" {
  description = "URL of the UNCOMPRESSED Ubuntu 24.04 cloud image (.img qcow2). Never a compressed (.xz) image — that forces an SSH-based import."
  type        = string
  default     = "https://cloud-images.ubuntu.com/noble/current/noble-server-cloudimg-amd64.img"
}
