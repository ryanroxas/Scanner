output "public_ip" {
  description = "Public IPv4 address of the scanner instance."
  value       = aws_instance.scanner.public_ip
}

output "public_dns" {
  description = "Public DNS name of the scanner instance."
  value       = aws_instance.scanner.public_dns
}

output "ssh_command" {
  description = "Ready-to-run SSH command for the operator."
  value       = "ssh ubuntu@${aws_instance.scanner.public_ip}"
}
