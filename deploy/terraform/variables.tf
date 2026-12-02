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

variable "operator_cidr" {
  description = "CIDR allowed to reach the instance over SSH (the operator's /32). Supplied by deploy-scanner.sh."
  type        = string
}

variable "project_tag" {
  description = "Value of the Project tag applied to every resource; also the teardown filter."
  type        = string
  default     = "jrox-scanner"
}
