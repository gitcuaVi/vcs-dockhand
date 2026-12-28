module.exports = {
  apps: [
    {
      name: "freshdesk_connector",
      script: "freshdesk_connector.js",
      env: {
        SOCKET_FRESHDESK_PORT: 3001
      }
    },
    {
      name: "ami_connector",
      script: "ami_for_connector.js",
      env: {
        SOCKET_CTI_PORT: 3002,
        SOCKET_FRESHDESK_PORT: 3001
      }
    }
  ]
}
