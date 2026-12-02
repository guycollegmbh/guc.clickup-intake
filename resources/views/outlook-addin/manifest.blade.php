<OfficeApp xmlns="http://schemas.microsoft.com/office/appforoffice/1.1"
           xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
           xmlns:bt="http://schemas.microsoft.com/office/officeappbasictypes/1.0"
           xmlns:mailappor="http://schemas.microsoft.com/office/mailappversionoverrides/1.0"
           xsi:type="MailApp">
  <Id>{{ $id }}</Id>
  <Version>{{ $version }}</Version>
  <ProviderName>GUYCOLLE GmbH</ProviderName>
  <DefaultLocale>de-DE</DefaultLocale>
  <DisplayName DefaultValue="{{ $name }}"/>
  <Description DefaultValue="Mails direkt in Outlook als ClickUp-Task erstellen, an den Support weiterleiten oder verwerfen."/>
  <IconUrl DefaultValue="{{ $icon(64) }}"/>
  <HighResolutionIconUrl DefaultValue="{{ $icon(128) }}"/>
  <SupportUrl DefaultValue="{{ $appUrl }}/"/>
  <AppDomains>
    <AppDomain>{{ $appUrl }}</AppDomain>
  </AppDomains>
  <Hosts>
    <Host Name="Mailbox"/>
  </Hosts>
  <Requirements>
    <Sets>
      <Set Name="Mailbox" MinVersion="1.1"/>
    </Sets>
  </Requirements>
  <FormSettings>
    <Form xsi:type="ItemRead">
      <DesktopSettings>
        <SourceLocation DefaultValue="{{ $taskpaneUrl }}"/>
        <RequestedHeight>450</RequestedHeight>
      </DesktopSettings>
    </Form>
  </FormSettings>
  <Permissions>ReadItem</Permissions>
  <Rule xsi:type="RuleCollection" Mode="Or">
    <Rule xsi:type="ItemIs" ItemType="Message" FormType="Read"/>
  </Rule>
  <DisableEntityHighlighting>false</DisableEntityHighlighting>
  <VersionOverrides xmlns="http://schemas.microsoft.com/office/mailappversionoverrides/1.0" xsi:type="VersionOverridesV1_0">
    <VersionOverrides xmlns="http://schemas.microsoft.com/office/mailappversionoverrides/1.1" xsi:type="VersionOverridesV1_1">
      <Requirements>
        <bt:Sets DefaultMinVersion="1.5">
          <bt:Set Name="Mailbox"/>
        </bt:Sets>
      </Requirements>
      <Hosts>
        <Host xsi:type="MailHost">
          <DesktopFormFactor>
            <FunctionFile resid="Taskpane.Url"/>
            <ExtensionPoint xsi:type="MessageReadCommandSurface">
              <OfficeTab id="TabDefault">
                <Group id="ClickUpIntake.Group">
                  <Label resid="Group.Label"/>
                  <Control xsi:type="Button" id="ClickUpIntake.OpenPane">
                    <Label resid="Button.Label"/>
                    <Supertip>
                      <Title resid="Button.Label"/>
                      <Description resid="Button.Tooltip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.16"/>
                      <bt:Image size="32" resid="Icon.32"/>
                      <bt:Image size="80" resid="Icon.80"/>
                    </Icon>
                    <Action xsi:type="ShowTaskpane">
                      <SourceLocation resid="Taskpane.Url"/>
                      <SupportsPinning>true</SupportsPinning>
                    </Action>
                  </Control>
                </Group>
              </OfficeTab>
            </ExtensionPoint>
          </DesktopFormFactor>
          <MobileFormFactor>
            <FunctionFile resid="Taskpane.Url"/>
            <ExtensionPoint xsi:type="MobileMessageReadCommandSurface">
              <Group id="ClickUpIntake.MobileGroup">
                <Label resid="Group.Label"/>
                <Control xsi:type="MobileButton" id="ClickUpIntake.MobileOpenPane">
                  <Label resid="Button.Label"/>
                  <Icon xsi:type="bt:MobileIconList">
                    <bt:Image size="25" scale="1" resid="Icon.25"/>
                    <bt:Image size="25" scale="2" resid="Icon.50"/>
                    <bt:Image size="25" scale="3" resid="Icon.75"/>
                    <bt:Image size="32" scale="1" resid="Icon.32"/>
                    <bt:Image size="32" scale="2" resid="Icon.64"/>
                    <bt:Image size="32" scale="3" resid="Icon.96"/>
                    <bt:Image size="48" scale="1" resid="Icon.48"/>
                    <bt:Image size="48" scale="2" resid="Icon.96"/>
                    <bt:Image size="48" scale="3" resid="Icon.144"/>
                  </Icon>
                  <Action xsi:type="ShowTaskpane">
                    <SourceLocation resid="Taskpane.Url"/>
                  </Action>
                </Control>
              </Group>
            </ExtensionPoint>
          </MobileFormFactor>
        </Host>
      </Hosts>
      <Resources>
        <bt:Images>
@foreach ($iconSizes as $size)
          <bt:Image id="Icon.{{ $size }}" DefaultValue="{{ $icon($size) }}"/>
@endforeach
        </bt:Images>
        <bt:Urls>
          <bt:Url id="Taskpane.Url" DefaultValue="{{ $taskpaneUrl }}"/>
        </bt:Urls>
        <bt:ShortStrings>
          <bt:String id="Group.Label" DefaultValue="{{ $name }}"/>
          <bt:String id="Button.Label" DefaultValue="An ClickUp"/>
        </bt:ShortStrings>
        <bt:LongStrings>
          <bt:String id="Button.Tooltip" DefaultValue="Öffnet die Sidebar, um aus dieser Mail einen ClickUp-Task zu erstellen."/>
        </bt:LongStrings>
      </Resources>
    </VersionOverrides>
  </VersionOverrides>
</OfficeApp>
