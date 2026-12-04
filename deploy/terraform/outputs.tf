output "public_ip" {
  description = "Public IPv4 address of the scanner instance."
  value       = aws_instance.scanner.public_ip
}

output "public_dns" {
  description = "Public DNS name of the scanner instance."
  value       = aws_instance.scanner.public_dns
}

output "url" {
  description = "HTTPS URL for the scanner console (self-signed cert — expect a browser warning)."
  value       = "https://${aws_instance.scanner.public_ip}/"
}

output "ssh_command" {
  description = "Ready-to-run SSH command for the operator."
  value       = "ssh ubuntu@${aws_instance.scanner.public_ip}"
}

output "admin_email" {
  description = "Admin login email."
  value       = var.admin_email
}

output "admin_password" {
  description = "Admin login password (generated if not supplied)."
  value       = local.admin_password
  sensitive   = true
}
