variable "region" {
  description = "AWS region to deploy the scanner instance into."
  type        = string
  default     = "us-east-1"
}

variable "instance_type" {
  description = "EC2 instance type for the scanner."
  type        = string
  default     = "t3.small"
}

variable "ssh_public_key_path" {
  description = "Path to the operator's SSH public key, injected into the instance."
  type        = string
  default     = "~/.ssh/id_ed25519.pub"
}

variable "ssh_private_key_path" {
  description = "Path to the matching SSH private key. Terraform uses it to deliver the app and run provisioning during apply."
  type        = string
  default     = "~/.ssh/id_ed25519"
}

variable "operator_cidr" {
  description = "CIDR allowed to reach the instance over SSH + HTTPS. Defaults to the apply host's public /32 (resolved by http data source)."
  type        = string
  default     = ""
}

variable "project_tag" {
  description = "Value of the Project tag applied to every resource; also the teardown filter."
  type        = string
  default     = "jrox-scanner"
}

variable "admin_email" {
  description = "Admin login email seeded into the app on boot."
  type        = string
  default     = "operator@scanner.local"
}

variable "admin_password" {
  description = "Admin login password. Leave blank to auto-generate a strong one (shown in outputs)."
  type        = string
  default     = ""
  sensitive   = true
}
