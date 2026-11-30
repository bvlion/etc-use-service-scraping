require 'selenium-webdriver'
require 'net/http'

module InjectFirstLoginNavigationTimeout
  def get(url)
    unless @has_injected_login_timeout
      @has_injected_login_timeout = true
      puts 'verification=injected_timeout'
      raise Selenium::WebDriver::Error::TimeoutError, 'Local test injection before network access'
    end

    super
  end
end

module CountSlackWithoutSending
  def post_form(_address, _parameters)
    @verification_slack_calls = verification_slack_calls + 1
    response = Net::HTTPOK.new('1.1', '200', 'OK')
    response.instance_variable_set(:@read, true)
    response.body = 'ok'
    response
  end

  def verification_slack_calls
    @verification_slack_calls || 0
  end
end

Selenium::WebDriver::Driver.prepend(InjectFirstLoginNavigationTimeout)
Net::HTTP.singleton_class.prepend(CountSlackWithoutSending)
at_exit do
  puts "verification_slack_calls=#{Net::HTTP.verification_slack_calls}"
  exit 1 unless Net::HTTP.verification_slack_calls == 1
end
