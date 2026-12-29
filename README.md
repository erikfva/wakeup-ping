# wakeup-ping
PHP script used to keep services active, with a restriction that puts them into a dormant state when they are inactive (for free accounts).

## Requirements

- PHP v7.1

## Use

To execute a Github Action

Call the php script with POST method with body: 

{
  "url": "https://api.github.com/repos/your-account/your-project/actions/workflows/your-workflow.yml/dispatches",
  "method": "POST",
  "headers": {
    "Accept": "application/vnd.github+json",
    "Authorization": "Bearer your-github-token-with-run-workflow-permissions",
    "X-GitHub-Api-Version": "2022-11-28",
    "User-Agent": "vm-manager-wakeup/1.0",
    "Content-Type": "application/json"
  },
  "params": {
    "ref": "main",
    "inputs": {
      "environment": "production",
      "task": "deploy",
      "debug": true
    }
  }
}
