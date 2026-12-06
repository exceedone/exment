#!/usr/bin/env python3
"""Checks of the cloud templates (installer/aws, installer/azure), without any cloud account.

- No secret in the outputs: the values of the Outputs of the CloudFormation template and of
  azuredeploy.json must not name a password or a secret (nor read one, as listKeys does).
- No password parameter in the CloudFormation template (RDS keeps it in Secrets Manager).
- The address range for SSH is a required parameter (no default).
- The scripts that run on the server are written out (with sample settings) to the folder given
  as the first argument, for "bash -n" and shellcheck.

Usage: python3 installer/tests/cloud_templates.py OUT_DIR
"""
import json
import os
import re
import sys

import yaml

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
CFN = os.path.join(ROOT, 'installer', 'aws', 'exment.yaml')
ARM = os.path.join(ROOT, 'installer', 'azure', 'azuredeploy.json')
AZURE_BOOTSTRAP = os.path.join(ROOT, 'installer', 'azure', 'bootstrap.sh')

SECRET_WORDS = re.compile(
    r'password|secret|SecretString|resolve:secretsmanager|resolve:ssm-secure|listKeys|listSecrets|connectionString',
    re.IGNORECASE,
)

errors = []


def error(message):
    errors.append(message)
    print('NG: ' + message)


class CfnLoader(yaml.SafeLoader):
    pass


def _tag(loader, suffix, node):
    name = 'Ref' if suffix == 'Ref' else 'Fn::' + suffix
    if isinstance(node, yaml.ScalarNode):
        value = loader.construct_scalar(node)
    elif isinstance(node, yaml.SequenceNode):
        value = loader.construct_sequence(node, deep=True)
    else:
        value = loader.construct_mapping(node, deep=True)
    return {name: value}


CfnLoader.add_multi_constructor('!', _tag)


def check_cfn(out_dir):
    with open(CFN, encoding='utf-8') as f:
        template = yaml.load(f, Loader=CfnLoader)

    for name, param in template.get('Parameters', {}).items():
        if re.search('password|secret', name, re.IGNORECASE) or param.get('NoEcho'):
            error(f'CloudFormation: parameter {name} looks like a secret; keep secrets in Secrets Manager')
    if 'Default' in template['Parameters'].get('AdminCidr', {}):
        error('CloudFormation: AdminCidr must have no default')

    for name, output in template.get('Outputs', {}).items():
        value = json.dumps(output.get('Value'))
        if SECRET_WORDS.search(value):
            error(f'CloudFormation: the output {name} names a secret: {value}')
    print(f'CloudFormation: {len(template.get("Outputs", {}))} outputs checked')

    # the user data, with sample values in place of ${...}
    sub = template['Resources']['Instance']['Properties']['UserData']['Fn::Base64']['Fn::Sub']
    text = sub[0] if isinstance(sub, list) else sub
    text = re.sub(r'\$\{AWS::Region\}', 'ap-northeast-1', text)
    samples = {'Language': 'en', 'DbMode': 'external', 'InstallerSha256': '0' * 64}
    text = re.sub(r'\$\{([A-Za-z0-9.]+)\}', lambda m: samples.get(m.group(1), 'sample-' + m.group(1).lower()), text)
    if '${' in text:
        error('CloudFormation: the user data has a ${ that Fn::Sub would not replace')
    with open(os.path.join(out_dir, 'aws-userdata.sh'), 'w', encoding='utf-8', newline='\n') as f:
        f.write(text)
    match = re.search(r"<<'EXMENT_BOOTSTRAP'\n(.*?)\nEXMENT_BOOTSTRAP\n", text, re.DOTALL)
    if not match:
        error('CloudFormation: the bootstrap script is not found in the user data')
    else:
        with open(os.path.join(out_dir, 'aws-bootstrap.sh'), 'w', encoding='utf-8', newline='\n') as f:
            f.write(match.group(1) + '\n')


def check_arm(out_dir):
    with open(ARM, encoding='utf-8') as f:
        template = json.load(f)

    params = template.get('parameters', {})
    if 'defaultValue' in params.get('adminCidr', {}):
        error('Azure: adminCidr must have no default')
    for name, param in params.items():
        if re.search('password|secret', name, re.IGNORECASE) and param.get('type', '').lower() != 'securestring':
            error(f'Azure: parameter {name} must be a secure string')

    outputs = template.get('outputs', {})
    for name, output in outputs.items():
        if output.get('type', '').lower() in ('securestring', 'secureobject'):
            error(f'Azure: the output {name} is a secure value')
        value = json.dumps(output.get('value'))
        if SECRET_WORDS.search(value) or SECRET_WORDS.search(name):
            error(f'Azure: the output {name} names a secret: {value}')
    print(f'Azure: {len(outputs)} outputs checked')

    with open(AZURE_BOOTSTRAP, encoding='utf-8') as f:
        bootstrap = f.read()
    header = '\n'.join([
        '#!/bin/bash',
        "INSTALLER_URL='https://exment.net/downloads/install.sh'",
        "INSTALLER_SHA256_URL='https://exment.net/downloads/install.sh.sha256'",
        "INSTALLER_SHA256=''",
        "LANGUAGE='en'",
        "DOMAIN=''",
        "EMAIL=''",
        "ADDRESS='203.0.113.10'",
        "DB_MODE='external'",
        "DB_HOST='sample.mysql.database.azure.com'",
        "DB_ADMIN_USER='exmentadmin'",
        "KEY_VAULT_SECRET_URL='https://sample.vault.azure.net/secrets/mysql-admin-password'",
        "KEY_VAULT_RESOURCE='https://vault.azure.net'",
        '',
    ])
    with open(os.path.join(out_dir, 'azure-customdata.sh'), 'w', encoding='utf-8', newline='\n') as f:
        f.write(header + bootstrap)


def main():
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    out_dir = sys.argv[1]
    os.makedirs(out_dir, exist_ok=True)
    check_cfn(out_dir)
    check_arm(out_dir)
    if errors:
        sys.exit(f'{len(errors)} problem(s)')
    print('OK')


if __name__ == '__main__':
    main()
