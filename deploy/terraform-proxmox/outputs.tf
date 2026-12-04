output "public_ip" {
  description = "The VM's static IPv4 address (without the CIDR prefix) — the address deploy-scanner.sh reaches it on."
  value       = element(split("/", var.ip_cidr), 0)
}
