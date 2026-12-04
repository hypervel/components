FROM alpine:3.22

RUN apk add --no-cache bash openssh-server rsync sudo

COPY sshd_config /etc/ssh/sshd_config
COPY entrypoint.sh /usr/local/bin/ssh-server-entrypoint
COPY keys/clients/*.pub /usr/local/share/ssh/client-keys/
COPY keys/hosts/ /usr/local/share/ssh/host-keys/

RUN chmod +x /usr/local/bin/ssh-server-entrypoint \
    && chmod 600 /usr/local/share/ssh/host-keys/ssh_server_* \
    && chmod 644 /usr/local/share/ssh/host-keys/*.pub

EXPOSE 22 9000

ENTRYPOINT ["/usr/local/bin/ssh-server-entrypoint"]
