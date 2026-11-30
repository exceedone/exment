// Exment on one Azure VM (Ubuntu 24.04), set up by the Exment installer for Linux servers.
// Optional: Azure Database for MySQL Flexible Server (private access), a domain with HTTPS.
// azuredeploy.json is built from this file (az bicep build --file main.bicep --outfile azuredeploy.json);
// CI checks that it is up to date.

targetScope = 'resourceGroup'

@description('The region of the resources.')
param location string = resourceGroup().location

@description('The prefix of the names of the resources.')
@minLength(1)
@maxLength(20)
param namePrefix string = 'exment'

@description('The size of the VM (2 GB of memory or more).')
param vmSize string = 'Standard_B2s'

@description('The size of the OS disk, in GB.')
@minValue(30)
@maxValue(1024)
param osDiskSizeGB int = 30

@description('The type of the OS disk.')
@allowed([
  'StandardSSD_LRS'
  'Premium_LRS'
  'Standard_LRS'
])
param osDiskType string = 'StandardSSD_LRS'

@description('The user name for SSH.')
param adminUsername string = 'azureuser'

@description('The SSH public key of adminUsername (such as "ssh-ed25519 AAAA..."). Password login is turned off.')
param sshPublicKey string

@description('The IPv4 range allowed to connect to port 22 (SSH), such as 203.0.113.10/32 (your own address). Ports 80 and 443 are open to everyone.')
param adminCidr string

@description('The language of the installer messages and of the Exment release.')
@allowed([
  'en'
  'ja'
])
param language string = 'en'

@description('Optional. The domain of the site (such as exment.example.com), for HTTPS with Let\'s Encrypt. Point its A record to the publicIpAddress output; the VM waits up to 60 minutes for it.')
param domainName string = ''

@description('The e-mail address for Let\'s Encrypt. Needed with domainName or useAzureDnsName.')
param email string = ''

@description('true: HTTPS on the Azure DNS name of the public IP (<dnsLabelPrefix>.<region>.cloudapp.azure.com), when domainName is empty. Needs email.')
param useAzureDnsName bool = false

@description('The DNS label of the public IP (unique in the region).')
param dnsLabelPrefix string = toLower('${namePrefix}-${uniqueString(resourceGroup().id)}')

@description('mariadb / mysql: installed on the VM (the lowest cost). azure-mysql: Azure Database for MySQL Flexible Server, private access only, automated backups; its admin password is generated and kept in Key Vault.')
@allowed([
  'mariadb'
  'mysql'
  'azure-mysql'
])
param databaseType string = 'mariadb'

@description('The compute size of the MySQL Flexible Server (with azure-mysql).')
param mysqlSkuName string = 'Standard_B1ms'

@description('The tier of mysqlSkuName.')
@allowed([
  'Burstable'
  'GeneralPurpose'
  'MemoryOptimized'
])
param mysqlSkuTier string = 'Burstable'

// 8.4 is only in the preview API versions of Microsoft.DBforMySQL/flexibleServers (2025-06-01-preview
// and later); the stable ones (2023-12-30, 2024-12-30) list 5.7 and 8.0.21. A one-click template
// stays on a stable API version, so 8.0.21 until a stable version lists 8.4.
@description('The MySQL version (with azure-mysql).')
@allowed([
  '8.0.21'
])
param mysqlVersion string = '8.0.21'

@description('The storage of the MySQL Flexible Server, in GB.')
@minValue(20)
param mysqlStorageGB int = 20

@description('The admin user of the MySQL Flexible Server. Exment gets a user of its own.')
param mysqlAdminLogin string = 'exmentadmin'

@description('Leave the default: a new password is generated at each deployment and kept in Key Vault only.')
@secure()
param mysqlAdminPassword string = 'Ex-${newGuid()}'

@description('The URL of the Exment installer for Linux servers (install.sh).')
param installerUrl string = 'https://exment.net/downloads/install.sh'

@description('The URL of the sha256 of install.sh (used when installerSha256 is empty).')
param installerSha256Url string = 'https://exment.net/downloads/install.sh.sha256'

@description('Optional. The sha256 of install.sh, to pin the version you checked. When empty, it is read from installerSha256Url. The VM stops when the download does not match.')
param installerSha256 string = ''

var useMysql = databaseType == 'azure-mysql'
var suffix = uniqueString(resourceGroup().id, namePrefix)
var vmSubnetName = 'vm'
var mysqlSubnetName = 'mysql'
var keyVaultSecretName = 'mysql-admin-password'
// Key Vault Secrets User
var keyVaultSecretsUserRole = '4633458b-17de-408a-b874-0445c86b69e6'

resource nsg 'Microsoft.Network/networkSecurityGroups@2023-11-01' = {
  name: '${namePrefix}-nsg'
  location: location
  properties: {
    securityRules: [
      {
        name: 'http'
        properties: {
          priority: 100
          direction: 'Inbound'
          access: 'Allow'
          protocol: 'Tcp'
          sourceAddressPrefix: '*'
          sourcePortRange: '*'
          destinationAddressPrefix: '*'
          destinationPortRange: '80'
        }
      }
      {
        name: 'https'
        properties: {
          priority: 110
          direction: 'Inbound'
          access: 'Allow'
          protocol: 'Tcp'
          sourceAddressPrefix: '*'
          sourcePortRange: '*'
          destinationAddressPrefix: '*'
          destinationPortRange: '443'
        }
      }
      {
        name: 'ssh-from-admin'
        properties: {
          priority: 120
          direction: 'Inbound'
          access: 'Allow'
          protocol: 'Tcp'
          sourceAddressPrefix: adminCidr
          sourcePortRange: '*'
          destinationAddressPrefix: '*'
          destinationPortRange: '22'
        }
      }
    ]
  }
}

resource vnet 'Microsoft.Network/virtualNetworks@2023-11-01' = {
  name: '${namePrefix}-vnet'
  location: location
  properties: {
    addressSpace: {
      addressPrefixes: [
        '10.20.0.0/16'
      ]
    }
    subnets: concat(
      [
        {
          name: vmSubnetName
          properties: {
            addressPrefix: '10.20.0.0/24'
            networkSecurityGroup: {
              id: nsg.id
            }
          }
        }
      ],
      useMysql
        ? [
            {
              name: mysqlSubnetName
              properties: {
                addressPrefix: '10.20.1.0/24'
                delegations: [
                  {
                    name: 'mysql-flexible-server'
                    properties: {
                      serviceName: 'Microsoft.DBforMySQL/flexibleServers'
                    }
                  }
                ]
              }
            }
          ]
        : []
    )
  }
}

resource publicIp 'Microsoft.Network/publicIPAddresses@2023-11-01' = {
  name: '${namePrefix}-ip'
  location: location
  sku: {
    name: 'Standard'
  }
  properties: {
    publicIPAllocationMethod: 'Static'
    dnsSettings: {
      domainNameLabel: dnsLabelPrefix
    }
  }
}

resource nic 'Microsoft.Network/networkInterfaces@2023-11-01' = {
  name: '${namePrefix}-nic'
  location: location
  properties: {
    ipConfigurations: [
      {
        name: 'ipconfig1'
        properties: {
          privateIPAllocationMethod: 'Dynamic'
          subnet: {
            id: resourceId('Microsoft.Network/virtualNetworks/subnets', vnet.name, vmSubnetName)
          }
          publicIPAddress: {
            id: publicIp.id
          }
        }
      }
    ]
  }
}

resource privateDnsZone 'Microsoft.Network/privateDnsZones@2020-06-01' = if (useMysql) {
  name: '${namePrefix}-${suffix}.private.mysql.database.azure.com'
  location: 'global'
}

resource privateDnsLink 'Microsoft.Network/privateDnsZones/virtualNetworkLinks@2020-06-01' = if (useMysql) {
  parent: privateDnsZone
  name: '${namePrefix}-vnet'
  location: 'global'
  properties: {
    registrationEnabled: false
    virtualNetwork: {
      id: vnet.id
    }
  }
}

resource mysql 'Microsoft.DBforMySQL/flexibleServers@2023-12-30' = if (useMysql) {
  name: '${namePrefix}-mysql-${suffix}'
  location: location
  sku: {
    name: mysqlSkuName
    tier: mysqlSkuTier
  }
  properties: {
    version: mysqlVersion
    administratorLogin: mysqlAdminLogin
    administratorLoginPassword: mysqlAdminPassword
    storage: {
      storageSizeGB: mysqlStorageGB
      autoGrow: 'Enabled'
    }
    backup: {
      backupRetentionDays: 7
      geoRedundantBackup: 'Disabled'
    }
    highAvailability: {
      mode: 'Disabled'
    }
    network: {
      delegatedSubnetResourceId: resourceId('Microsoft.Network/virtualNetworks/subnets', vnet.name, mysqlSubnetName)
      privateDnsZoneResourceId: privateDnsZone.id
    }
  }
  dependsOn: [
    privateDnsLink
  ]
}

resource mysqlDatabase 'Microsoft.DBforMySQL/flexibleServers/databases@2023-12-30' = if (useMysql) {
  parent: mysql
  name: 'exment'
  properties: {
    charset: 'utf8mb4'
    collation: 'utf8mb4_unicode_ci'
  }
}

resource keyVault 'Microsoft.KeyVault/vaults@2023-07-01' = if (useMysql) {
  name: 'kv${suffix}'
  location: location
  properties: {
    tenantId: subscription().tenantId
    sku: {
      family: 'A'
      name: 'standard'
    }
    enableRbacAuthorization: true
    enableSoftDelete: true
    softDeleteRetentionInDays: 7
  }
}

resource keyVaultSecret 'Microsoft.KeyVault/vaults/secrets@2023-07-01' = if (useMysql) {
  parent: keyVault
  name: keyVaultSecretName
  properties: {
    value: mysqlAdminPassword
  }
}

// a shell string in single quotes: '...'
var q = '\''
var qq = '\'"\'"\''
var siteDomain = !empty(domainName) ? domainName : (useAzureDnsName ? publicIp.properties.dnsSettings.fqdn : '')
var bootstrapSettings = join(
  [
    '#!/bin/bash'
    '# Exment on an Azure VM, from the template of Exment (installer/azure/main.bicep).'
    'INSTALLER_URL=${q}${replace(installerUrl, q, qq)}${q}'
    'INSTALLER_SHA256_URL=${q}${replace(installerSha256Url, q, qq)}${q}'
    'INSTALLER_SHA256=${q}${replace(installerSha256, q, qq)}${q}'
    'LANGUAGE=${q}${language}${q}'
    'DOMAIN=${q}${replace(siteDomain, q, qq)}${q}'
    'EMAIL=${q}${replace(email, q, qq)}${q}'
    'ADDRESS=${q}${publicIp.properties.ipAddress}${q}'
    'DB_MODE=${q}${useMysql ? 'external' : databaseType}${q}'
    'DB_HOST=${q}${useMysql ? mysql!.properties.fullyQualifiedDomainName : ''}${q}'
    'DB_ADMIN_USER=${q}${replace(mysqlAdminLogin, q, qq)}${q}'
    'KEY_VAULT_SECRET_URL=${q}${useMysql ? '${keyVault!.properties.vaultUri}secrets/${keyVaultSecretName}' : ''}${q}'
    'KEY_VAULT_RESOURCE=${q}https://${skip(environment().suffixes.keyvaultDns, 1)}${q}'
    ''
  ],
  '\n'
)

resource vm 'Microsoft.Compute/virtualMachines@2024-03-01' = {
  name: '${namePrefix}-vm'
  location: location
  identity: {
    type: 'SystemAssigned'
  }
  properties: {
    hardwareProfile: {
      vmSize: vmSize
    }
    securityProfile: {
      securityType: 'TrustedLaunch'
      uefiSettings: {
        secureBootEnabled: true
        vTpmEnabled: true
      }
    }
    storageProfile: {
      imageReference: {
        publisher: 'Canonical'
        offer: 'ubuntu-24_04-lts'
        sku: 'server'
        version: 'latest'
      }
      osDisk: {
        createOption: 'FromImage'
        diskSizeGB: osDiskSizeGB
        managedDisk: {
          storageAccountType: osDiskType
        }
        deleteOption: 'Delete'
      }
    }
    osProfile: {
      computerName: take('${namePrefix}-vm', 15)
      adminUsername: adminUsername
      customData: base64('${bootstrapSettings}${loadTextContent('bootstrap.sh')}')
      linuxConfiguration: {
        disablePasswordAuthentication: true
        ssh: {
          publicKeys: [
            {
              path: '/home/${adminUsername}/.ssh/authorized_keys'
              keyData: sshPublicKey
            }
          ]
        }
      }
    }
    networkProfile: {
      networkInterfaces: [
        {
          id: nic.id
        }
      ]
    }
  }
  dependsOn: [
    mysqlDatabase
    keyVaultSecret
  ]
}

// the VM reads the admin password of MySQL once, to make the database user of Exment
resource secretReader 'Microsoft.Authorization/roleAssignments@2022-04-01' = if (useMysql) {
  scope: keyVaultSecret
  name: guid(keyVaultSecret.id, vm.id, keyVaultSecretsUserRole)
  properties: {
    roleDefinitionId: subscriptionResourceId('Microsoft.Authorization/roleDefinitions', keyVaultSecretsUserRole)
    principalId: vm.identity.principalId
    principalType: 'ServicePrincipal'
  }
}

var siteBase = !empty(siteDomain) ? 'https://${siteDomain}' : 'http://${publicIp.properties.ipAddress}'

@description('The URL of Exment.')
output siteUrl string = '${siteBase}/'

@description('Open it when the setup on the VM is done (about 10 minutes; see progressCommand) and follow the web installer of Exment.')
output installUrl string = '${siteBase}/admin/install'

@description('The public IP address of the VM (the A record of domainName points here).')
output publicIpAddress string = publicIp.properties.ipAddress

@description('The Azure DNS name of the public IP.')
output azureDnsName string = publicIp.properties.dnsSettings.fqdn

@description('Connect to the VM.')
output sshCommand string = 'ssh ${adminUsername}@${publicIp.properties.ipAddress}'

@description('On the VM, follow the setup.')
output progressCommand string = 'sudo tail -f /var/log/exment-bootstrap.log'

@description('On the VM, show the setup token that the first page of the web installer asks for.')
output setupTokenCommand string = 'sudo cat /root/exment-setup-token.txt'

@description('On the VM, show the database settings that the web installer asks for (root only).')
output databaseSettingsCommand string = 'sudo cat /root/exment-db.txt'

@description('On the VM, after the web installer, close the setup.')
output lockCommand string = 'sudo bash /root/install.sh --lock'

@description('The host of the MySQL Flexible Server (reachable from the virtual network only).')
output mysqlHost string = useMysql ? mysql!.properties.fullyQualifiedDomainName : ''
